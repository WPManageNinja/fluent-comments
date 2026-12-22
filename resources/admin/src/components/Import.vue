<template>
    <div class="flc_page flc_page_narrow">
        <PageHeader
            :heading="$t('Import')"
            :description="$t('Bring your comments over from Disqus.')"
            :show-save="false"
        />

        <section class="flc_card flc_card_feature" v-loading="starting">
            <header class="flc_card_head">
                <h2>{{ $t('Import from Disqus') }}</h2>
                <p>{{ $t('Choose the export file Disqus emailed you; it ends in .xml.gz. It is read here in your browser and checked against the comments already on this site, so the ones Disqus copied into WordPress are not added twice. Nothing is added until you press Import, and nobody is emailed.') }}</p>
            </header>

            <div class="flc_import_file">
                <input
                    ref="file"
                    id="flc_import_file"
                    class="screen-reader-text"
                    type="file"
                    accept=".gz,.xml,application/gzip,application/xml,text/xml"
                    @change="read"
                />
                <el-button :loading="reading" @click="$refs.file.click()">
                    {{ fileName ? $t('Choose another file') : $t('Choose the export file') }}
                </el-button>
                <span v-if="fileName" class="flc_muted">{{ fileName }}</span>
            </div>

            <template v-if="summary">
                <p class="flc_import_summary">
                    {{ $t('%1$s comments, %2$s to %3$s. Left out: %4$s deleted and %5$s marked as spam on Disqus.', summary.comments, year(summary.first), year(summary.last), summary.deleted, summary.spam) }}
                </p>

                <div v-if="summary.hosts.length > 1 || !hostIsSite" class="flc_field flc_field_stacked">
                    <label>
                        <strong>{{ $t('Addresses') }}</strong>
                        <span>{{ $t('Disqus files comments under the address of the page they were on. Tick the ones that are this site, old addresses included; leave out staging copies and other sites.') }}</span>
                    </label>
                    <div class="flc_import_choices">
                        <el-checkbox v-for="item in summary.hosts" :key="item.host" v-model="hosts" :value="item.host" @change="stale()">
                            {{ item.host }} <span class="flc_muted">· {{ $_n('%s comment', '%s comments', item.comments) }}</span>
                        </el-checkbox>
                    </div>
                </div>

                <div class="flc_field flc_field_stacked">
                    <label for="flc_import_mine">
                        <strong>{{ $t('Your Disqus account') }}</strong>
                        <span>{{ $t('Your comments are linked to your account here, %s, so they show your photo and the Author badge. A Disqus username is an account Disqus signed in, so nobody else\'s comments come with it.', user.name) }}</span>
                    </label>
                    <el-select
                        id="flc_import_mine"
                        v-model="mine"
                        class="flc_import_mine"
                        multiple
                        filterable
                        :placeholder="$t('None of these are mine')"
                        @change="stale()"
                    >
                        <el-option v-for="item in accounts" :key="item.username" :value="item.username" :label="item.name + ' (' + item.username + ')'">
                            <span class="flc_import_option">
                                <span>{{ item.name }} <span class="flc_muted">{{ item.username }}</span></span>
                                <span class="flc_muted">{{ $_n('%s comment', '%s comments', item.comments) }}</span>
                            </span>
                        </el-option>
                    </el-select>
                </div>

                <div class="flc_import_actions">
                    <el-button type="primary" :disabled="!hosts.length" :loading="checking" @click="check()">
                        {{ $t('Check what would be added') }}
                    </el-button>
                    <span v-if="checking" class="flc_muted">{{ progressText }}</span>
                </div>
            </template>
        </section>

        <section v-if="result" class="flc_card">
            <header class="flc_card_head">
                <h2>{{ result.counts.new ? $_n('%s comment to add', '%s comments to add', result.counts.new) : $t('Nothing to add') }}</h2>
                <p>{{ $t('Already here: %s. They stay as they are.', result.counts.here) }}</p>
                <p v-if="result.counts.link">{{ $_n('%s of yours already here will be linked to your account. Only the account changes.', '%s of yours already here will be linked to your account. Only the account changes.', result.counts.link) }}</p>
                <p v-if="result.counts.mentions">{{ $_n('%s already here mentions someone as a Disqus code, like @name:disqus. It will show their name instead.', '%s already here mention someone as a Disqus code, like @name:disqus. They will show the names instead.', result.counts.mentions) }}</p>
            </header>

            <ul v-if="leftOut.length" class="flc_import_left">
                <li v-for="item in leftOut" :key="item.label">{{ item.label }}</li>
            </ul>

            <div v-if="result.lost.length" class="flc_import_lost">
                <p class="flc_muted">{{ $t('These pages are not on this site any more, so their comments have nowhere to go:') }}</p>
                <ul>
                    <li v-for="item in result.lost" :key="item.link">
                        <a :href="item.link" target="_blank" rel="noopener">{{ item.title || item.link }}</a>
                        <span class="flc_muted"> · {{ $_n('%s comment', '%s comments', item.comments) }}</span>
                    </li>
                </ul>
            </div>

            <table v-if="result.new.length" class="flc_import_table">
                <colgroup>
                    <col class="flc_import_col_by">
                    <col>
                </colgroup>
                <thead>
                    <tr>
                        <th>{{ $t('By') }}</th>
                        <th>{{ $t('Comment') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in result.new" :key="item.id">
                        <td>
                            {{ item.name || $t('Anonymous') }}
                            <span v-if="isMine(item)" class="flc_import_yours">{{ $t('yours') }}</span>
                            <span class="flc_import_date">{{ day(item.date) }}</span>
                        </td>
                        <td>
                            <a :href="item.link" target="_blank" rel="noopener" class="flc_import_post">{{ item.post }}</a>
                            <span class="flc_import_excerpt">{{ item.reply ? $t('Reply: %s', item.excerpt) : item.excerpt }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>

            <div v-if="result.counts.new || result.counts.link || result.counts.mentions" class="flc_import_actions">
                <el-button type="primary" :loading="importing" @click="run()">
                    {{ result.counts.new ? $_n('Import %s comment', 'Import %s comments', result.counts.new) : $t('Import') }}
                </el-button>
                <span v-if="importing" class="flc_muted">{{ progressText }}</span>
            </div>
        </section>

        <section v-if="history.length" class="flc_card">
            <header class="flc_card_head">
                <h2>{{ $t('Imported before') }}</h2>
                <p>{{ $t('Undo deletes the comments that import added and puts the ones it linked back to no account. Nothing else that was here before it is touched.') }}</p>
            </header>

            <ul class="flc_email_list">
                <li v-for="entry in history" :key="entry.id" class="flc_email_row">
                    <div class="flc_import_entry">
                        <strong>
                            {{ $_n('%s comment added', '%s comments added', entry.count) }}<template v-if="entry.linked">, {{ $_n('%s linked', '%s linked', entry.linked) }}</template>
                        </strong>
                        <span class="flc_muted">{{ entry.date }}</span>
                    </div>
                    <el-button :loading="undoing === entry.id" @click="undo(entry)">{{ $t('Undo') }}</el-button>
                </li>
            </ul>
        </section>
    </div>
</template>

<script type="text/babel">
import PageHeader from './PageHeader.vue';
import {parseDisqusStream, summarize, usernames, toBatches} from '../lib/disqus.js';

/**
 * Import › Disqus. The export is read here, in the browser, so a large one
 * is never uploaded whole, and sent to the server a few whole threads at a
 * time: once to check (nothing written), once to import. Every rule about
 * what is already here and what is added is on the server (DisqusImport).
 *
 * The export stays in memory, not in the component's reactive state: Vue
 * would wrap every one of its comments in a proxy for nothing.
 */
let data = null;

export default {
    name: 'Import',
    components: {PageHeader},
    data() {
        return {
            starting: false,
            reading: false,
            checking: false,
            importing: false,
            undoing: '',
            site: '',
            user: {id: 0, name: ''},
            fileName: '',
            summary: null,
            accounts: [],
            hosts: [],
            mine: [],
            result: null,
            history: [],
            done: 0,
            total: 0
        }
    },
    computed: {
        hostIsSite() {
            return this.summary && this.summary.hosts.length === 1 && this.summary.hosts[0].host === this.site;
        },
        progressText() {
            return this.total ? this.$t('%1$s of %2$s comments', this.done, this.total) : '';
        },
        leftOut() {
            const counts = this.result ? this.result.counts : {};
            const lines = [];

            if (counts.no_post) {
                lines.push({label: this.$_n('%s on pages that are not on this site', '%s on pages that are not on this site', counts.no_post)});
            }
            if (counts.deleted) {
                lines.push({label: this.$_n('%s deleted on Disqus', '%s deleted on Disqus', counts.deleted)});
            }
            if (counts.spam) {
                lines.push({label: this.$_n('%s marked as spam on Disqus', '%s marked as spam on Disqus', counts.spam)});
            }

            return lines;
        }
    },
    methods: {
        year(date) {
            return String(date || '').slice(0, 4);
        },
        day(date) {
            return String(date || '').slice(0, 10);
        },
        isMine(item) {
            return item.username && this.mine.some(name => name.toLowerCase() === item.username.toLowerCase());
        },
        stale() {
            this.result = null;
        },
        read(event) {
            const file = event.target.files && event.target.files[0];
            event.target.value = '';

            if (!file) {
                return;
            }

            this.reading = true;
            this.summary = null;
            this.result = null;
            data = null;

            parseDisqusStream(file.stream())
                .then(parsed => {
                    data = parsed;
                    this.fileName = file.name;
                    this.summary = summarize(parsed);
                    this.accounts = usernames(parsed);

                    const site = this.summary.hosts.filter(item => item.host === this.site).map(item => item.host);
                    this.hosts = site.length ? site : [];

                    // Offered, never assumed beyond the name: the accounts
                    // whose Disqus name is this account's name are ticked.
                    const name = this.user.name.trim().toLowerCase();
                    this.mine = this.accounts.filter(item => name && String(item.name).trim().toLowerCase() === name).map(item => item.username);
                })
                .catch(error => this.$handleError(error && error.message ? error.message : error))
                .finally(() => {
                    this.reading = false;
                });
        },
        names() {
            const names = {};

            this.accounts.forEach(item => {
                names[item.username] = item.name;
            });

            return names;
        },
        /**
         * One batch after another: a later batch's replies can hang from an
         * earlier batch's comments only once those are in.
         */
        send(action, extra = {}) {
            const batches = toBatches(data, this.hosts);
            const names = this.names();
            const results = [];

            this.done = 0;
            this.total = batches.reduce((sum, batch) => sum + batch.comments.length, 0);

            return batches.reduce((chain, batch) => chain.then(() => {
                return this.$post(action, {
                    ...extra,
                    payload: JSON.stringify({...batch, names, usernames: this.mine})
                }).then(response => {
                    results.push(response);
                    this.done += batch.comments.length;
                });
            }), Promise.resolve()).then(() => results);
        },
        check() {
            this.checking = true;
            this.result = null;

            this.send('import-check')
                .then(results => {
                    const counts = {};

                    results.forEach(response => {
                        Object.keys(response.counts).forEach(key => {
                            counts[key] = (counts[key] || 0) + response.counts[key];
                        });
                    });

                    this.result = {
                        counts,
                        new: [].concat(...results.map(response => response.new)).sort((a, b) => a.date < b.date ? -1 : 1),
                        lost: [].concat(...results.map(response => response.lost))
                    };
                })
                .catch(error => this.$handleError(error))
                .finally(() => {
                    this.checking = false;
                    this.total = 0;
                });
        },
        run() {
            const count = this.result.counts.new;
            const link = this.result.counts.link;
            const added = count ? this.$_n(
                '%s comment will be added with its original date.',
                '%s comments will be added with their original dates.',
                count
            ) : '';
            const linked = link ? this.$_n(
                '%s of yours already here will be linked to your account.',
                '%s of yours already here will be linked to your account.',
                link
            ) : '';
            const mentions = this.result.counts.mentions;
            const named = mentions ? this.$_n(
                '%s already here will show a name instead of a Disqus code.',
                '%s already here will show names instead of Disqus codes.',
                mentions
            ) : '';
            const undo = count || link ? this.$t('You can undo it on this page.') : '';

            this.$confirm(
                [added, linked, named, undo].filter(Boolean).join(' '),
                this.$t('Import these comments?'),
                {confirmButtonText: this.$t('Import'), cancelButtonText: this.$t('Cancel'), type: 'warning'}
            )
                .then(() => {
                    const bytes = new Uint8Array(6);
                    crypto.getRandomValues(bytes);
                    const run = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
                    let added = 0;
                    let linkedNow = 0;

                    this.importing = true;

                    return this.send('import-run', {run})
                        .then(results => {
                            results.forEach(response => {
                                added += response.added;
                                linkedNow += response.linked;
                                this.history = response.history || this.history;
                            });
                            this.$notify.success([
                                added ? this.$_n('%s comment imported.', '%s comments imported.', added) : '',
                                linkedNow ? this.$_n('%s linked to your account.', '%s linked to your account.', linkedNow) : '',
                                mentions ? this.$_n('%s now shows a name instead of a Disqus code.', '%s now show names instead of Disqus codes.', mentions) : ''
                            ].filter(Boolean).join(' ') || this.$t('Nothing to change.'));
                            this.result = null;
                        })
                        .catch(error => this.$handleError(error))
                        .finally(() => {
                            this.importing = false;
                            this.total = 0;
                        });
                })
                .catch(() => {});
        },
        undo(entry) {
            this.$confirm(
                this.$t('The comments this import added are deleted for good, and the ones it linked go back to no account.'),
                this.$t('Undo this import?'),
                {confirmButtonText: this.$t('Delete them'), cancelButtonText: this.$t('Cancel'), type: 'warning'}
            )
                .then(() => {
                    this.undoing = entry.id;

                    return this.$post('import-undo', {run: entry.id})
                        .then(response => {
                            this.$notify.success(response.message);
                            this.history = response.history || [];
                            this.result = null;
                        })
                        .catch(error => this.$handleError(error))
                        .finally(() => {
                            this.undoing = '';
                        });
                })
                .catch(() => {});
        }
    },
    mounted() {
        this.starting = true;

        this.$get('import-start')
            .then(response => {
                this.site = response.host;
                this.user = response.user;
                this.history = response.history || [];
            })
            .catch(error => this.$handleError(error))
            .finally(() => {
                this.starting = false;
            });
    },
    unmounted() {
        data = null;
    }
}
</script>
