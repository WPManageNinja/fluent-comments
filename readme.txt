=== FluentComments - AJAX Comments, Anti-Spam & Comment Email Notifications ===
Contributors: techjewel, wpmanageninja
Tags: comments, ajax comments, spam protection, antispam, comment notification
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AJAX comments with layered spam protection and no CAPTCHA. Threaded replies, load more, and 5 editable notification emails. Free, no pro version.

== Description ==

**FluentComments replaces the WordPress comment form with a fast, modern, AJAX powered one, and it stops comment spam before it ever reaches your moderation queue.**

Comments post without a page reload. Replies thread properly. Spam is blocked by several layers working together, so your readers never have to solve a CAPTCHA. And every email your site sends because somebody commented, whether that email goes to the commenter, the post author or you, can be rewritten in your own words with your own logo and colors.

FluentComments works on classic themes, block (FSE) themes and page builders. Every feature is free. **There is no pro version, no upsell and no paid add-on.** The whole plugin is open source on [GitHub](https://github.com/WPManageNinja/fluent-comments/).

= FluentComments at a glance =

* **AJAX comments.** Post a comment or a reply with no page reload.
* **Comment spam protection.** Signed tokens, a honeypot, a timing check and rate limits, with no CAPTCHA for your readers.
* **Threaded replies** that follow your WordPress discussion depth.
* **A formatting toolbar** for bold, italic, links, inline code, code blocks and quotes. It writes plain marks readers can also type by hand (`**bold**`, `*italic*`, `[text](https://…)`, backticks, ``` fences, `> `), saved as ordinary HTML.
* **Long comments fold.** A comment longer than about twelve lines shows its first lines and fades out, with **Show more** to read the rest - one button per comment, code included. Long code in a short comment folds the same way. Switch it off under Settings ("Fold long comments"); set `--fcom-comment-max-height` and `--fcom-code-max-height` to show more or fewer lines.
* **"Load more" pagination** instead of 400 comments in one request: about 50 comments at a time, replies counted, and a conversation is never split between two loads. Readers can sort **Newest** or **Oldest** first.
* **Five comment notification emails.** Each one can be edited, previewed and switched off.
* **An email template designer.** Your logo, your colors, your footer and your From address, shared by all five.
* **Works on block (FSE) and classic themes alike** with nothing to place, plus a block and a `[fluent_comments]` shortcode for putting comments anywhere else.
* **Cache friendly.** There is no security nonce anywhere in the plugin, so a cached comment form never expires.
* **Light, dark and system** appearance for the admin screen.
* **Developer friendly.** A small, documented set of actions and filters.
* **100% free and open source**, GPLv2.

= Why FluentComments =

WordPress comments are a genuinely good feature buried under a form from 2010 and a spam problem that most people solve by turning comments off. FluentComments fixes both halves: how comments look and feel, and the flood of junk behind them.

= ⚡ Instant, AJAX powered commenting =

* Post a comment or a reply **without reloading the page**
* Threaded replies that follow your WordPress discussion depth setting
* **"Load more"** pagination instead of dumping 400 comments into one request
* Gravatar avatars, relative timestamps and a clean, modern card layout
* Fully responsive, and styled with CSS custom properties so your theme can restyle every part of it
* The whole interface is translatable

= 🛡️ Comment spam protection, without a CAPTCHA =

Spam is scored, not guessed at. A borderline comment is **held for moderation**, and only a conclusive failure is turned away. Nobody is asked to identify a traffic light.

* **Signed submission tokens.** Every comment needs a short lived, HMAC signed token that is issued in a separate request. A bot that posts blindly at your site never gets one.
* **Single use tokens, bound to a session cookie.** A token cannot be replayed, or lifted from another visitor's page.
* **A honeypot field** whose name comes from your site's own salt. It is different on every install, so it cannot be hard coded against.
* **A timing check.** A form submitted faster than a human could type is scored as suspicious.
* **Rate limiting**, keyed per session first and per IP only as a backstop. An office or a CDN exit address is never counted as one person.
* **Native form rejection.** Once FluentComments handles a post type, anything posted to the default WordPress endpoint without our fields is refused. Bots that skip your page and POST straight to `wp-comments-post.php` get nothing.
* Every threshold can be adjusted with a filter, and Akismet keeps working alongside it.

= ✉️ Five comment notification emails, all yours to rewrite =

FluentComments owns every notification your site sends about a comment, and puts them all on one screen:

1. **A held comment was approved.** Sent by FluentComments to the commenter.
2. **Someone replied in their thread.** Sent to everyone above the reply.
3. **A comment landed on their post.** Sent to the post author.
4. **A comment was posted.** WordPress's own notice, rewritten.
5. **A comment is waiting for review.** WordPress's own moderation notice, rewritten.

* Switch each one on or off from its own row. The switch takes effect immediately, with no save button.
* Edit the subject and body in a real WordPress editor. Smartcodes like `{{comment.author}}`, `{{post.title}}`, `{{receiver.name}}` and `{{comment.content}}` are filled in when the mail goes out.
* **Preview an email against a real comment from your site** before you send anything.
* A shared **template designer** for your logo, your colors, your footer text, and the From and Reply-To addresses.
* WordPress's own two notices are left completely alone until you explicitly ask to replace them. Upgrading the plugin never quietly changes an email your site was already sending.

= 🧩 Block themes, classic themes, page builders =

* A **FluentComments block** for the Site Editor, with its own title, avatar, color and border radius controls
* A `[fluent_comments]` shortcode that works anywhere, including page builders
* On a classic theme it takes over `comments_template` automatically, so there is nothing to place
* On a block theme it shows up wherever your templates have WordPress's **Comments** block, so there is nothing to place there either. Your templates are never edited: the Comments block stays in them, and switching FluentComments off brings WordPress's comments back
* If a template has no Comments block, the settings screen tells you which post types render through it
* Comments are as wide as your theme makes them. To line them up with your post's text instead, on any theme and any screen, turn on **Line comments up with the post text** in Settings

= ⚙️ Settings that don't fight WordPress =

The settings screen puts the WordPress Discussion options that actually matter next to the plugin's own: the moderation word lists, the link limit, threading depth, who may comment, and closing comments on old posts.

They are read and written **in place** as real WordPress options, never copied. This screen and Settings › Discussion can never disagree with each other.

= 🚀 Built for cached sites =

Assume every page on your site is served from a full page cache to somebody else. FluentComments does.

* **Nothing visitor specific is ever printed into the HTML.** No identity, no token, and no security nonce anywhere in the plugin, so a comment form served from cache can never fail with a stale security token.
* Comments **load when a reader scrolls near them**, so a reader who never does costs nothing: no comment in the page, no request. Or switch on "Put comments in the page for search engines" to write the first batch into the page itself.
* Everything per visitor is fetched **on intent**, when someone actually goes to comment.

= 🧑‍💻 For developers =

A small, documented extension API that works identically on both front ends:

* `fluent_comments/form_fields`: render your own fields into the form
* `fluent_comments/validate_submission`: reject a submission with a `WP_Error`
* `fluent_comments/comment_data`: adjust the comment before it reaches WordPress
* `fluent_comments/spam_score`: nudge the score up or down
* `fluent_comments/before_process` and `fluent_comments/after_added_comment`: act around the insert

Every comment goes through `wp_handle_comment_submission()`, the same function `wp-comments-post.php` uses, so core's validation, moderation rules and `comment_post` hook all behave exactly as they always did.

= 100% free, forever =

No pro version. No locked features. No "upgrade to unlock". Every feature described on this page is in the plugin you are about to install, and the source is on [GitHub](https://github.com/WPManageNinja/fluent-comments/) under GPLv2.

= Contribute on GitHub =

FluentComments is fully open source. If you want to contribute, or just report a bug, you are very welcome. The repository is on [GitHub](https://github.com/WPManageNinja/fluent-comments/).

= Other plugins by the WPManageNinja team =

* [FluentCart - Simple and Powerful eCommerce Plugin for WordPress](https://wordpress.org/plugins/fluent-cart/)
* [Fluent Forms - Fastest Contact Form Builder Plugin for WordPress](https://wordpress.org/plugins/fluentform/)
* [FluentSMTP - The Most Advanced SMTP, SES Plugin for WordPress](https://wordpress.org/plugins/fluent-smtp/)
* [FluentCRM - Email Marketing Automation and CRM Plugin for WordPress](https://wordpress.org/plugins/fluent-crm/)
* [Ninja Tables - Best WP DataTables Plugin for WordPress](https://wordpress.org/plugins/ninja-tables/)

== Installation ==

1. Install FluentComments from the WordPress.org plugin directory, or upload the plugin folder to `/wp-content/plugins/`.
2. Activate FluentComments from the Plugins page.
3. Go to **Comments › FluentComments** and pick the post types it should handle. That is the whole setup.

This works the same on a block (FSE) theme: FluentComments shows up wherever your templates have the **Comments** block. If a template has none, the settings screen tells you which post types are affected; add the Comments block, the **FluentComments** block or the `[fluent_comments]` shortcode to it.

== Frequently Asked Questions ==

= Is FluentComments really free? Is there a pro version? =

It is free, and there is no pro version. Every feature listed on this page is in the free plugin: the spam protection, all five emails, the template designer and the block. Nothing is held back, and the whole thing is GPLv2 open source on GitHub.

= How does FluentComments stop comment spam without a CAPTCHA? =

By making the submission itself expensive to fake. Posting a comment requires a short lived, cryptographically signed token that is issued in a separate request and tied to a session cookie, so it cannot be replayed or reused. On top of that there is a honeypot field with an install specific name, a minimum time between opening the form and submitting it, and rate limiting keyed per session with a per IP backstop. Anything posted straight to the default WordPress endpoint without our fields is refused outright. Suspicious submissions are scored and held for moderation rather than thrown away, and every threshold can be changed with a filter.

= Do I still need reCAPTCHA or a CAPTCHA plugin? =

No. FluentComments is built so your readers never have to prove they are human. The checks happen between the browser and your server, not in front of the person trying to leave a comment.

= Does it work with Akismet? =

Yes. Akismet inspects the comment itself and needs nothing from the form, so it runs normally alongside FluentComments.

= What if I use another anti-spam or CAPTCHA plugin on my comment form? =

FluentComments renders its own comment form, so a field another plugin wants to add, like a CAPTCHA or an extra question, is never printed on the page. Because nobody could fill that field in, running its validator anyway would reject every comment on your site. So those validators are skipped for the duration of a FluentComments submission. If you want to keep another plugin's check, add its callback to the `fluent_comments/allowed_comment_hooks` filter and render its field with the `fluent_comments/form_fields` action.

= Does it work with block (FSE) themes? =

Yes, with nothing to set up. FluentComments shows up wherever your theme's templates have WordPress's **Comments** block, which every default block theme has on its post template. Your templates are never edited. To put comments somewhere else, use the **FluentComments** block or the `[fluent_comments]` shortcode; the Comments block then stays out of the way rather than showing a second copy. The settings screen works out which template each post type renders through, looks inside it and its template parts, and tells you if one has nowhere for comments to go.

= Does it work with Elementor, Divi, Bricks and other page builders? =

Yes. Drop the `[fluent_comments]` shortcode into any builder's shortcode or text widget and the full comment list and form render there.

= Will it work with my caching plugin? =

Yes, and it is designed for it. Nothing visitor specific is printed into the page, so a cached comment form is still a valid one. There is no security nonce anywhere in the plugin, which means a form served from cache can never fail with the "your session has expired" error that nonce based forms hit. Everything per visitor is fetched on demand, only when someone actually goes to comment.

= Will it slow down my site? =

No. Comments load only when a reader scrolls near them, so a reader who never does downloads none of them and makes no extra request. There is no webfont, no external service and no third party script. Comments load in batches rather than all at once.

= Can I keep my existing comments? =

Yes. FluentComments uses the normal WordPress comments table and the normal WordPress comment functions. Nothing is migrated, copied or moved. These are your existing comments, displayed and protected better. Deactivate the plugin and your comments are still exactly where they were.

= Can I restyle the comments to match my theme? =

Usually you need nothing: the comments take their colours from your theme's own text colour, so they follow a light, dark or any other mode by themselves. To use your theme's colours instead, set a few `--fcom-*` custom properties in your theme's CSS, for every mode at once or per mode:

`.fluent_comments_wrap { --fcom-text-link: #0a7d6b; --fcom-primary-button: #0a7d6b; --fcom-primary-button-text: #fff; }`
`[data-theme="dark"] .fluent_comments_wrap { --fcom-text-link: #5eead4; }`

The ones you are most likely to want: `--fcom-text-link` (the accent), `--fcom-primary-text`, `--fcom-secondary-text`, `--fcom-primary-border`, `--fcom-thread-line` (the lines joining replies), `--fcom-primary-button` and `--fcom-primary-button-text`, `--fcom-avatar-size`, and `--fcom-avatar-size-reply` if replies should be smaller (unset, they are the same size). The block also exposes its title, avatars, colors and border radius in the editor sidebar.

= Does it respect my WordPress Discussion settings? =

Yes, with one exception. Threading depth, moderation keywords, disallowed keywords, the link limit, "comment author must have a previously approved comment", "users must be registered and logged in": all of them are real WordPress options that FluentComments reads and writes in place. The most useful ones are surfaced on the FluentComments screen so you do not have to go hunting for them.

The exception is "Comment author must fill out name and email", which FluentComments always applies to its own form whatever that box is set to. See the question below for why.

= Can I customize the comment notification emails? =

Yes, all five of them. Rewrite the subject and body of any email, use smartcodes like `{{comment.author}}` and `{{post.title}}`, preview it against a real comment from your site, and set a shared logo, color scheme, footer and From/Reply-To address for all of them. WordPress's own two notices are left untouched unless you explicitly choose to replace them.

= Can I add my own fields to the comment form? =

Yes. Use the `fluent_comments/form_fields` action to render them and `fluent_comments/validate_submission` to check them. They work identically on the block, the shortcode and the classic template. Because fields ship with the per request session payload rather than the cached page, anything time sensitive in them stays fresh.

= Do commenters have to give a name and email address? =

Yes, unless they are logged in. FluentComments always asks a logged out commenter for both, and it does not follow the WordPress "Comment author must fill out name and email" setting, which is why that option is not on our settings screen. The reason is the notification emails: every one of them is addressed by the commenter's email, so an anonymous comment quietly opts its author out of the reply notifications everybody else in the thread receives, and leaves you nothing to moderate on. Logged in commenters are never asked, because WordPress already has both from their account. The WordPress setting itself is untouched and still applies to any post type FluentComments is not handling.

= My site is behind Cloudflare or a load balancer. Do I need to do anything? =

Usually not. Most managed hosts, and the Cloudflare plugin, put the visitor's real address into `REMOTE_ADDR` for you, and FluentComments reads it from there.

If yours does not, every visitor looks like the same address. The limit that matters follows a per visitor cookie rather than the IP, so nobody gets locked out, but the loose per IP ceiling then applies to the whole site at once. You can opt into reading proxy headers:

`add_filter('fluent_comments/trust_proxy_headers', '__return_true');`

Only do that when your origin server cannot be reached directly, bypassing the proxy. This setting trusts the header rather than verifying the proxy sent it, so on a directly reachable origin a visitor could set the header themselves and sidestep the per IP limit. It is also worth narrowing `fluent_comments/proxy_ip_headers` to the one header your proxy actually sets.

== Screenshots ==
1. Comments load and post without reloading the page, with threaded replies and an inline reply form
2. The settings screen: which post types FluentComments runs on, and the rules every comment is held to
3. Every notification email in one place, each one switched on or off from the row
4. Write your own subject and body in the WordPress editor, with placeholders for the comment, post and recipient
5. Every email previewed against a real comment from your own site before it goes out
6. One template design - logo, colors, footer and From address - shared by every email
7. The approval notice as the commenter receives it
8. The whole screen in dark mode, remembered per browser

== Changelog ==

= 2.2.0 =
* New: Import › Disqus. Bring comments over from a Disqus export: whole threads with their code and mentions, copies already on the site recognised and skipped, your own comments linked to your account, and an Undo for each import.
* New: people with no photo can show their initials, in a colour of their own. Choose "Initials (FluentComments)" under Settings › Discussion › Default Avatar.
* New: the comment box has a title bar with the comment count and, when you are signed in, your photo and name. The box takes the full width.
* New: a formatting toolbar for bold, italic, links, inline code, code blocks and quotes.
* New: Newest and Oldest order above the list.
* New: comments load as a reader gets near them, about 50 at a time with replies counted, with placeholders while they load. They can also be put in the page for search engines.
* New: long comments and long code fold behind "Show more".
* New: comments by the post's author are marked, and every name takes the accent colour.
* New: a link to a comment lands on it and marks it, even when it is in a later batch.
* Improved: the comment section follows the theme - its link colour, text colour, width and light or dark mode - and keeps clear of the window's edge.
* Improved: replies stop indenting at the thread depth setting and say who they answer. Replies to a held comment still show.
* Improved: the theme's comment count matches the section's; pingbacks are no longer counted.
* Improved: a signed-out commenter cannot use the email address of an account on the site.
* Fixed: code that lost its code block shows as code again, and one listing is one block.
* Fixed: comments are ordered by date, not by database ID.
* Fixed: on block themes the comment section shows up with nothing to place.

= 2.1.1 =
* Fixed: UI color issues for the Radio Buttons.
* Fixed: UI Flickering issues for the comment forms.

= 2.1.0 (Date: Aug 31, 2026) =
* New: an Emails screen. All five comment notification emails can be edited, previewed against a real comment, and switched on or off from one place.
* New: a shared email template designer for your logo, colors, footer text and From address.
* New: a FluentComments block for block (FSE) themes. The settings screen tells you which post types still need it.
* New: comments load in pages with a "Load more" button instead of all at once.
* New: the most useful WordPress Discussion settings now sit on the FluentComments screen.
* New: a rebuilt admin screen with light, dark and system appearance modes.
* Improved: much stronger spam protection, and a suspicious comment is now held for moderation instead of being turned away.
* Improved: comments are now written into the page itself instead of being fetched by JavaScript after it loads, so search engines and link previews can read them.
* Improved: the whole front end is translatable. Previously it was hard coded English.
* Changed: a name and email address are now always required from commenters who are not logged in, whatever the WordPress "Comment author must fill out name and email" setting says. That setting has been removed from the FluentComments screen; it still applies to any post type FluentComments is not handling. Every notification email is addressed by the commenter's email, so an anonymous comment quietly opts its author out of the replies everyone else in the thread receives.
* Fixed: comments that WordPress or Akismet marked as spam or trash could still trigger notification emails containing their contents.
* Fixed: re-approving a comment sent its notifications a second time.
* Fixed: pingbacks and trackbacks were emailed as if somebody had left a comment.
* Fixed: comments could be submitted on post types FluentComments was not switched on for.
* Fixed: on a cached site, the comment form could be served to the wrong visitor - showing a logged in reader the login notice, or leaving an anonymous one without the name and email fields.
* Fixed: comment times were saved in server time instead of UTC.
* Fixed: post authors got two emails for the same comment.
* Fixed: the comment form showed on posts with comments closed.
* Fixed: reply depth ignored your WordPress discussion settings.
* Fixed: the block's "Show Avatars" option had no effect.
* Fixed: pingbacks and trackbacks appeared in the comment list.
* Please note: if you use another anti-spam or CAPTCHA plugin on your comment form, its check no longer runs on the FluentComments form. Akismet is not affected and keeps working.

= 2.0.0 (Date: Jul 07, 2025) =
* Added support for FSE themes
* Added email notifications for admins, authors and commenters
* Added an option to enable or disable email notifications
* Advanced spam protection with cryptographic tokens

= 1.0.1 (Date: May 18, 2024) =
* Added shortcode support for FSE themes
* Fixed minor CSS issues
* Checking logged in requirement for the comment form

= 1.0.0 (Date: Sep 30, 2023) =
* Initial release

== Upgrade Notice ==

= 2.1.0 =
All five comment notification emails can now be edited and previewed on one screen, there is a block for FSE themes, spam protection is much stronger, and comments are now readable by search engines. Two things to know: a name and email address are now always required from commenters who are not logged in, whatever your WordPress Discussion setting says; and if another anti-spam or CAPTCHA plugin adds a field to your comment form, its check no longer runs.
