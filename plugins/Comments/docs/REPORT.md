# Comments & discussion

What was built, what was decided and why, and what to look at yourself. Branch `feature/comments-discussions` (from
`6.x-dev`).

## Summary

A new core plugin, **Comments**, activated by default, adds threaded conversations to Matomo. Users with at least
view access can comment and reply (one level), mention team members with `@` (autocomplete), attach up to three live
reports (a KPI with sparkline and change, or a table of the top 1–10 rows), react with five emoji, and watch a
conversation with the bell. Mentioned users get an email right away; watchers get at most one email per conversation
per hour. Emails are written in each recipient's language.

Everything generic lives in the Comments plugin. A plugin that owns objects registers a "reference type" with one
event and mounts one Vue component, so goals, dashboards, annotations and others can get conversations without
touching Comments.

## Decisions

Where the brief was silent, "standard behaviour" from GitHub, Linear, Jira and Google Docs was applied.

**People and permissions**
- Matomo users have no display name, so the login is shown as the name and the avatar shows initials from the login.
- Mention suggestions include super users (they have access to every site) and yourself, as GitHub and Slack do.
  Mentioning yourself sends no email. Suggestions never contain email addresses, for anyone, admins included.
- Invited users who haven't accepted yet can't be mentioned.
- Authors edit their own comments; nobody edits someone else's. Admins can delete only their own comments; super
  users can delete anyone's.
- The thread renders nothing for the anonymous user. The API refuses them too, even with view access.
- Access of email recipients is read from Matomo's `access` table right before sending, as UsersManager and scheduled
  reports do. The `Access.modifyUserAccess` event only adjusts the current request's user, so it can't be applied to
  other users.
- Caches that depend on permissions (the report catalogue, a reference type's cache) are kept per login, because a
  bulk request can run sub-requests as different users.

**Deleted users, websites and objects**
- A deleted user's comments stay, shown as "Deleted user"; the login is removed from them, and their reactions and
  watches are deleted.
- A login counts as the author, reactor, watcher or mentioned user only if that user exists and registered no later
  than the comment, reaction or watch was stored. So a new user who later gets a deleted user's login doesn't become
  the author of the old comments (no edit or delete rights), and inherits no reactions, watches, mentions or emails.
  Registration dates are read once per page with the logins already collected, never per comment.
- Site and user deletion are handled synchronously by event listeners. A daily task applies the deletions those
  listeners missed (plugin deactivated, a request that died, an exception swallowed by UsersManager), in batches:
  select ids with `LIMIT`, change by id, loop. It keeps no state and is idempotent. `activate()` runs it too.
- When an owning plugin deletes objects, it posts `Comments.deleteReferences`; Comments deletes their comments,
  reactions and watches in batches, without emails. The owning plugin needs no dependency on Comments.
- As a safety net, a second daily task asks every registered reference type which objects still exist
  (`getExistingReferenceIds()`) and deletes the conversations about the others. Soft-deleted objects count as gone.
  Types that aren't registered (their plugin may only be deactivated) are never swept.
- Deleting a comment empties its text and attached reports in the database, so deleted content leaves no trace. The
  row stays, so a deleted top-level comment keeps its replies ("This comment was deleted").

**Content**
- Mentions are typed as `@login`; the autocomplete inserts it. Known mentions are highlighted like chips behind the text
  area, and shown as chips in posted comments. A typed `@[login]` stays literal text (escaped). An `@` inside a link is
  part of the link.
- Comments are plain text, at most 5,000 characters. `http://` and `https://` addresses become links that open in a
  new tab with `rel="noopener noreferrer nofollow"`. Long words wrap, and right-to-left paragraphs align right.
- At most 100 replies per top-level comment, so a page of the thread (50 top-level comments with their replies) stays
  bounded. It is a soft cap: under concurrency a few more can be saved.
- You can't reply directly to a deleted comment. You can still reply to its replies, and the thread goes on.
- Editing changes the text only; attached reports stay. Edited comments show "(edited)" with the time.
- Saving is consistent: a new comment and the watches it implies are saved in one transaction. Events and emails run
  after the commit, each with its own error handling, so a failing listener never makes a saved comment look failed.
- Concurrent edits of the same comment: the last write wins. The edit reads the current row with `SELECT … FOR UPDATE`,
  so an edit of a comment deleted meanwhile changes nothing.
- Reactions show the total and the first 10 names per emoji, then "and N others".

**Layout**
- Reply, add reaction and edit are icon buttons. Delete is in a ⋯ menu.
- The author line shows "40 minutes ago" for a day, then the date and time in the **site's** timezone, using the
  user's 12/24-hour setting.
- The sort control is Matomo's select without a label (screen readers still get one). The bell has a hover state;
  watching is a filled blue bell, not watching an outlined bell.
- Form controls use Matomo's `Field` component, and dates use Matomo's period and date-range pickers. The comment text
  area stays a native `<textarea>` styled like Matomo's: `Field` has no hook for the caret position and key handling
  that @mention autocomplete needs.
- The thread and the composers stay on screen while the list reloads; a failed reload shows an inline error with
  "Try again". What is being typed (text, attached reports, mentions) is kept per conversation and target (new comment
  or reply to a comment) for the page's lifetime, so it survives re-sorting, a failed reload or a failed post.
- A failed post, reply or edit (any error, the rate limits included) is shown inline under the text area, as plain
  text without Matomo's development-mode backtrace.
- Answers that arrive late (autocomplete for a previous query, a list for a conversation no longer shown) are
  ignored. Comments posted before "Load more" keep their place: pages and new comments are merged by id in the
  selected order.

**Reports in comments**
- Each attached report is a Matomo card; its link to the full report uses the "show" (eye) icon, as other reports do.
  Tables use Matomo's report table (`table.dataTable`), as in widgets, without the widget scroller, whose negative
  margins are meant for full-width widget cards. Long labels are cut with "…" and the full label is in the tooltip.
- Embeds store the report's parameters too (for example `idGoal`), because a goal's report is only identified with
  them. An embed can only point to a report in the viewer's report metadata, never to any other API method.
- Reports about all websites (the All Websites dashboard) can't be attached, because a conversation belongs to one
  website.
- Relative dates (`yesterday`, `last7`) are frozen when posting, in the site's timezone. Several periods become the
  range they cover. A range covers at most 366 days (`EmbedValidator::MAX_RANGE_DAYS`): longer ones are refused when
  previewing and saving, and one stored before the cap shows "This report is not available" without requesting data.
- An attached report keeps its own segment (or none) whatever segment the page has: the page's segment is removed from
  the raw query string while the report is fetched. Value, comparison, sparkline and "Open report" all use the
  stored segment.
- The KPI change compares with the previous period of the same length. The sparkline shows at least 30 days.
- Tables show 1–10 rows, 5 by default, chosen in the picker only: a selector inside the embed would change what
  everyone sees on a stored comment.
- The picker shows the controls on the left and a live preview on the right. The date uses a copy of Matomo's period
  selector (the same button, arrows, period list and calendars, for the attached report only; Matomo's own selector
  always changes the page's date). It offers only the periods enabled in Matomo's UI, reloads the report list when
  the date changes, explains ranges over the cap, and enables Attach only once the preview of exactly the current
  selection loaded.
- Emails never name attached reports (they would be read with the author's permissions): they show "[Attached
  report]" or "[2 attached reports]".

**Links**
- A link to one comment adds `comment=<id>` to the hash parameters on pages with Matomo's `#?…` routing, and
  `#comment-<id>` elsewhere. The thread asks the API which page lists the comment (`getCommentLocation`), loads that
  page directly however far down it is ("Show earlier comments" goes back to the start), then scrolls to the comment,
  focuses it and highlights it. After a failed first load, the lookup runs again on retry.

**Emails and watching**
- Mention emails (for new comments and replies only; edits send none, see "No mention emails for edits") are sent
  right after the API response: the work
  waits until PHP shuts down, then the response is completed (output flushed, session closed,
  `fastcgi_finish_request()` or `litespeed_finish_request()`) and the emails are sent. Without either (e.g. Apache with
  mod_php) they are sent at the end of the request; on the command line right away. A mail failure is logged and never
  affects the saved comment. There is no retry.
- Watchers get an hourly digest instead of an email per comment: one email per conversation and watcher with the
  comments since the last run, quoting at most 5 (oldest first), then "And N more comments."; the single-comment email
  when only one is left. Left out for a recipient: their own comments, comments that mention them (they got the
  mention email), deleted comments, and conversations they can't see any more (access read when sending, plus the
  reference type's `isVisibleToUser()`). Edited comments show their current text.
- The digest keeps a cursor (the last comment id processed) in the option table, with no queue table and no new
  column. A run takes the newest id as a snapshot, moves the cursor before sending, and sends the comments in between;
  comments posted during the run wait for the next. The first run only sets the cursor. A run that dies never sends
  an email twice; its remaining digests are skipped.
- The emails of one request, and of one digest run, go over one SMTP connection (a small core change, see
  Architecture).
- You start watching when you post or reply, or when someone mentions you in a new comment or reply (not by
  editing), unless you stopped watching that
  conversation before. A mentioned user who stopped watching keeps it that way; their email says so and has no "Stop
  watching" link.
- "Stop watching" in an email needs a login, then shows a confirmation, then stops watching on a POST with a nonce,
  and goes back to the conversation with a notification.
- Footers, the bell's tooltips and the "now watching" notification say that watchers get at most one email per
  conversation per hour.

**No mention emails for edits (F-01)**
- Deliberately, for now: editing a comment never sends mention emails, and a mention added while editing doesn't make
  that user watch the conversation. Only new comments and replies send mention emails. A mention added by an edit
  still shows as a mention chip. In edit mode the composer says "Mentions added while editing don't send a
  notification. Post a reply to notify someone."
- Reason: security finding F-01 (Medium). When edits notified newly added mentions, a user who owns a comment could
  call `Comments.updateComment` repeatedly, removing and re-adding a mention, so that every re-add sent another
  mention email. This bypassed the comment rate limits, because `CommentService::update()` only compared mentions with
  the immediately preceding text.
- Trade-off: to notify someone they forgot to mention, users post a reply. Also, the digest leaves out comments whose
  current text mentions the recipient (it assumes the mention email was sent), so a watcher whose mention was added by
  an edit before the hourly run gets no email about that comment.
- Sending mention emails for edits later requires tackling that risk first. The approach: record the notified users
  per comment in a table with `(idcomment, login)` as primary key, insert with `INSERT IGNORE`, and email only the
  users whose row was newly inserted, so nobody is notified twice about the same comment however often it's edited.
  Optionally add a cap on mention emails per author and recipient per hour.

**Abuse limits**
- Per user, across all websites: at most 25 comments and replies in a rolling 5 minutes and 150 in a rolling 24 hours.
  Every row the user created in the window counts, deleted comments included, so deleting and posting again doesn't
  get around it. The short limit says "You've posted a lot of comments in a short time. Please wait a few minutes and
  try again."; the daily one has its own message and is checked first.
- For everyone together: at most 75 in a rolling 5 minutes and 500 in a rolling 24 hours, replies and deleted comments
  included ("Too many comments are being posted on this Matomo right now. Please try again in a few minutes."). The
  per-user limits are checked first.
- The limits are counted before saving, without locks or transactions: a few extra comments can get through under
  concurrency, which is acceptable for limits against floods and runaway scripts.
- The per-user count is an index range scan on `(login, created_at)`. The global check needs no index: it reads the
  N-th newest comment by primary key (`ORDER BY idcomment DESC LIMIT 1 OFFSET N-1`) and compares its `created_at`
  with the window, a bounded scan that relies on ids growing with time.
- At most 20 distinct mentioned users per comment, on add and on edit (the whole resulting comment counts). The
  composer stops suggesting people at the cap and says why.
- At most 3 attached reports per comment (`EmbedValidator::MAX_EMBEDS`).
- Edits and reactions are not rate limited; neither sends emails. All limits apply to super users too; they are configurable (see
  Configuration).

**Moderation log**
- When a super user deletes someone else's comment, ActivityLog records `Comments/CommentDeletedByModerator`: who
  deleted it, whose comment it was ("Deleted user" for a deleted account), the website, and the conversation (the
  reference type's label and the object's title). Deleting your own comment isn't logged. The entry never stores or
  shows the comment's text.
- ActivityLog shows descriptions as plain text and knows a fixed list of item types, so the conversation's address is
  appended as text, only while the object still exists. The entry carries ActivityLog's website item, but no user
  item, which would show an email address.
- The class lives in `plugins/Comments/Activity/` and is discovered by ActivityLog. Comments doesn't depend on
  ActivityLog and works unchanged without it.

## Configuration

`[Comments]` section (override in `config/config.ini.php`). Setting a number of comments to 0 disables that limit.

| Setting | Default | Meaning |
|---|---|---|
| `rate_limit_burst_comments` | 25 | Comments and replies one user may post within `rate_limit_burst_seconds` |
| `rate_limit_burst_seconds` | 300 | The user's short window, in seconds |
| `rate_limit_daily_comments` | 150 | Comments and replies one user may post within `rate_limit_daily_seconds` |
| `rate_limit_daily_seconds` | 86400 | The user's long window, in seconds |
| `rate_limit_global_burst_comments` | 75 | Comments and replies everyone together may post within `rate_limit_global_burst_seconds` |
| `rate_limit_global_burst_seconds` | 300 | The global short window, in seconds |
| `rate_limit_global_daily_comments` | 500 | Comments and replies everyone together may post within `rate_limit_global_daily_seconds` |
| `rate_limit_global_daily_seconds` | 86400 | The global long window, in seconds |

```ini
[Comments]
rate_limit_burst_comments = 25
rate_limit_burst_seconds = 300
rate_limit_daily_comments = 150
rate_limit_daily_seconds = 86400
rate_limit_global_burst_comments = 75
rate_limit_global_burst_seconds = 300
rate_limit_global_daily_comments = 500
rate_limit_global_daily_seconds = 86400
```

**TODO:** add these settings, with their comments, to `config/global.ini.php`.

## Architecture

- **Comments plugin:**
  - storage: 3 tables, and one option (the digest's cursor)
  - API: 11 methods
  - permissions
  - mention parsing
  - embeds: validation, plus rendering through Matomo's own `API.getProcessedReport` with the viewer's permissions
  - reactions, watching and emails
  - rate limits (`RateLimit`)
  - Vue components: thread, comment, composer, embed card, report picker, period selector
- **Reference types** are registered with the event `Comments.addReferenceTypes`. Each one is a subclass of the
  `@api` class `ReferenceType`, which provides:
  - id, label, title and URL;
  - an access check: the object exists, belongs to the website and the user may see it;
  - who may get emails about an object (`isVisibleToUser()`);
  - which objects still exist (`getExistingReferenceIds()`, for the daily safety net).
- **The event approach** was chosen because Matomo uses events for cross-plugin registration, and because the owning
  plugin's class is only loaded when Comments posts the event. The owning plugin keeps working with Comments
  deactivated or absent.
- **Mounting:** the host plugin checks whether the Comments module is loaded and mounts `CommentThread`. There is no
  hard dependency between the two plugins.
- **Other events:** `Comments.commentAdded`, `Comments.commentUpdated` and `Comments.commentDeleted` are posted after
  the change was committed; a failing listener is logged and doesn't fail the request. Owning plugins post
  `Comments.deleteReferences` when they delete objects.
- **Scheduled tasks** (`Comments\Tasks`): `sendWatcherDigests` (hourly), and `cleanUpDeletedSitesAndUsers` and
  `deleteConversationsOfDeletedObjects` (daily, lowest priority).
- **Email** uses Matomo's mail class, its email layout, an HTML part and a text part, each built in the recipient's
  language. Mention emails are sent after the response (`Notifications\AfterResponse`, with an injectable
  `RequestFinisher`); watchers get the hourly digest (`Notifications\DigestSender`). The emails of one request or one
  digest run share one SMTP connection through `Piwik\Mail\Transport::sendBatch()`, new in core: it reuses one
  PHPMailer with `SMTPKeepAlive` while a callback sends mails, empties it between mails and closes the connection at
  the end.

## API changes

New `Comments` API. Write methods only accept POST. A browser session token must be in the POST body, also inside a
bulk request.

| Method | Purpose |
|---|---|
| `getComments(idSite, referenceType, referenceId, sort=oldest, after=0)` | A page of 50 top-level comments with replies, count, watch state |
| `addComment(idSite, referenceType, referenceId, content, idParent=0, embeds)` | Comment or reply, up to 3 embeds and 20 mentions; rate limited |
| `updateComment(idSite, idComment, content)` | Own comments only, at most 20 mentions; sends no emails |
| `deleteComment(idSite, idComment)` | Own, or any as super user (soft delete, the text is removed) |
| `toggleReaction(idSite, idComment, emoji)` | `thumbsup`, `heart`, `smile`, `tada`, `eyes` |
| `setWatching(idSite, referenceType, referenceId, watching)` | Bell |
| `getMentionableUsers(idSite, referenceType, referenceId, query)` | Up to 10 logins, never emails |
| `getEmbeddableReports(idSite, period, date)` | `{periods, maxRangeDays, reports}`: the enabled UI periods, the longest attachable range (366 days) and the picker list (report metadata, KPI or table) |
| `getEmbed(idSite, idComment, index)` | Live data of one embed, or `available: false` |
| `previewEmbed(idSite, embed)` | Live data of a report being chosen, before it is attached (same checks, nothing stored) |
| `getCommentLocation(idSite, referenceType, referenceId, idComment, sort=oldest)` | `{found, idComment, topLevelId, after}`: the page that lists a comment, for links |

Reactions in `getComments` and `toggleReaction` carry `count`, the first 10 `users` and `others`.

New events: `Comments.addReferenceTypes`, `Comments.commentAdded`, `Comments.commentUpdated`,
`Comments.commentDeleted`, and `Comments.deleteReferences(int $idSite, string $referenceType, array $referenceIds)`
(posted by owning plugins, handled by Comments). New `@api` class: `Piwik\Plugins\Comments\ReferenceType`, with the
abstract methods `isVisibleToUser()` and `getExistingReferenceIds()`. New in core: `Piwik\Mail\Transport::sendBatch()`.
Developer changelog entries are in `CHANGELOG.md`.

## DB changes

Core version 6.1.0-b3. The update activates the Comments plugin, which creates its tables. Uninstalling the plugin
drops them. There is no Updates file of the plugin itself: it is unreleased, so the install schema is the schema.

- **`comment`:**
  - columns: `idcomment`, `idsite`, `reference_type`, `reference_id`, `parent_id`, `login`, `content`, `embeds` (JSON),
    `created_at`, `updated_at`, `deleted_at`;
  - index on `(idsite, reference_type, reference_id, idcomment)`, an index on `parent_id` to find replies, and
    `index_login_created_at (login, created_at)` for the per-user rate limit and user deletion;
  - reference columns are `ascii_bin`, so references compare exactly.
- **`comment_reaction`:** primary key `(idcomment, login, emoji)`, plus `created_at`; `index_login (login)`.
- **`comment_watch`:** primary key `(idsite, reference_type, reference_id, login)`, plus `watching` (1 or 0; 0 records
  an explicit stop) and `created_at`; `index_login (login)`.
- The `login` columns get the character set and collation of `user.login` at install, so joins with the users table
  also work on installations whose tables use an older collation.
- **Option** `Comments.watcherDigestCursor`: the id of the last comment the watchers' digest processed.

**Lifecycle:**
- Deleting a site deletes its comments, reactions and watches.
- Deleting a user deletes their reactions and watches, and anonymises their comments.
- Removing a user's access only hides comments from them and stops their emails; granting it again restores both.
- Deleting an object: the owning plugin posts `Comments.deleteReferences`; a daily task sweeps what was missed.
- Missed site and user deletions: the daily task and `activate()`.

**GDPR:** Matomo's GDPR tools cover visitor data, and comments are written by Matomo users, so they weren't extended.
User deletion already removes the personal link (the login) and the user's reactions and watches; deleting a comment
removes its text.

## Code to review manually

- `plugins/Comments/API.php`, `checkIsPostRequest()`: the CSRF rule, especially for session tokens in nested (bulk)
  requests.
- `plugins/Comments/Content/ContentParser.php`: the token format and escaping, mention boundaries, URL detection.
  Everything that becomes a mention or a link goes through it.
- `plugins/Comments/Embeds/EmbedValidator.php` and `ReportCatalog.php`: what an embed may point to (report metadata
  only), date freezing, and `exceedsMaxRange()` (day counting across leap years; malformed ranges count as too long).
- `plugins/Comments/Embeds/EmbedRenderer.php`: report URLs, previous-period maths, the sparkline window, and
  `withOwnSegment()`, which temporarily changes `$_SERVER['QUERY_STRING']` around the inner request (restored in
  `finally`): the only way to stop `Request::getRequestArrayFromString()` from reading the page's segment.
- `plugins/Comments/CommentService.php`, `add()` and `update()`: the transactions, what runs after commit, the
  `FOR UPDATE` read, the mention cap, and that `update()` sends no emails and adds no watchers (F-01).
- `plugins/Comments/SiteUsers.php`, `isSameAccount()`, and its uses in `CommentFormatter`, `API::isAuthor()`,
  `Notifier`, `DigestSender`, `ReactionDao::getSummaries()` and the clean-up queries: the rule for logins of deleted
  accounts.
- `plugins/Comments/Dao/*::cleanUpDeletedSitesAndUsers()`: the batch loops (select with `LIMIT`, change by id).
- `plugins/Comments/Dao/ReactionDao.php`, `getSummaries()`: the correlated count that limits the list to 10 names
  (MySQL 5.7 has no window functions).
- `plugins/Comments/Dao/LoginColumn.php`: reads `information_schema` at install.
- `plugins/Comments/Dao/CommentDao.php`, `markDeleted()`: the text and attachments are emptied.
- `plugins/Comments/RateLimit.php` and its call in `CommentService::add()`: config parsing and defaults, the order of
  the limits, no lock; `isGloballyReached()` and `CommentDao::getCreatedAtFromNewest()`.
- `core/Mail/Transport.php`: `sendBatch()` and `getBatchMailer()` (a core change). The reused PHPMailer is emptied
  between mails (recipients, reply-tos, attachments, custom headers, subject, bodies, HTML flag, date); check nothing
  else carries over. In test mode the mail passed to `Test.Mail.send` is a copy inside a batch.
- `plugins/Comments/Notifications/RequestFinisher.php` and `AfterResponse.php`: output-buffer flushing, session close,
  `ignore_user_abort()`, and that nothing after the shutdown callback depends on the response still being open.
- `plugins/Comments/Notifications/Notifier.php`: language switching around each email, error handling, recipient
  rules.
- `plugins/Comments/Notifications/DigestSender.php`: the cursor order (moved before sending), the exclusions, and the
  watch/registration rule.
- `plugins/Comments/Emails/CommentDigestEmail.php` and `templates/_commentDigestEmail.twig`: the texts and escaping.
- `plugins/Comments/Activity/CommentDeletedByModerator.php`: what is stored (no text), how "own comment" is decided
  (same login and the same account), and the existence check when the log is shown.
- `plugins/Comments/Comments.php`, `activate()`: the clean-up queries that join users and sites.
- `plugins/Comments/vue/src/CommentComposer/CommentComposer.vue`: caret handling, the mention overlay (alignment
  depends on matching text-area metrics), keyboard handling, the mention cap.
- `plugins/Comments/vue/src/CommentThread/CommentThread.vue`: `load()`, `showLinkedComment()` and `mergeComments()`;
  `drafts.ts`.
- `plugins/Comments/vue/src/api.ts`, `errorText()`: decoding with a detached textarea (text only, never HTML).
- `plugins/Comments/vue/src/EmbedPeriodSelector/EmbedPeriodSelector.vue`: a copy of Matomo's period selector's
  markup. It relies on the global `.periodSelector` / `.piwikSelector` styles, so changes to Matomo's selector can
  affect it.
- `core/Updates/6.1.0-b3.php`: on 6.x-dev the next version marker may already be taken by another branch.

## Follow-ups (not in v1)

- From the brief:
  - in-product notifications;
  - Markdown or rich text;
  - attachments;
  - comment counts in lists;
  - comments on reports, goals, dashboards and annotations;
  - resolving threads;
  - real-time updates.
- From this work:
  - a retry for mention emails (see "Decisions for the reviewer");
  - reply pagination ("Show more replies") for long threads;
  - optimistic revisions, so concurrent edits of the same comment are detected instead of last write wins;
  - a stable user id in core, so a user deleted and created again with the same login within the same second can't
    count as the old account;
  - a clickable link to the conversation in the moderation entry (needs a link item type in ActivityLog);
  - German and other translations via Weblate;
  - a public `LanguagesManager` helper for a user's email language.

## PR text

**Title:** Add Comments & discussion: threaded comments with mentions, live report embeds, reactions and watching

**Description:**

> Adds the core plugin **Comments** (activated by default; update 6.1.0-b3 activates it on existing installations).
>
> - Threaded comments (one level of replies) on any object a plugin registers through
>   `Comments.addReferenceTypes` / `Piwik\Plugins\Comments\ReferenceType`, shown with the `CommentThread` Vue component.
> - `@mentions` with autocomplete (users with access to the site, super users included, never emails).
> - Attach up to 3 live reports: a KPI with sparkline and change, or a table of its top 1–10 rows, rendered with the
>   viewer's permissions for the dates frozen at posting.
> - 5 reactions, watching (bell, automatic for participants and users mentioned in new comments). Mention emails (new comments and
>   replies; edits never notify) right after the response; watchers get at most one email per conversation per hour (a digest). Emails are in the recipient's
>   language and have a stop-watching link (login and confirmation required).
> - Abuse limits: per-user and global rate limits (configurable in `[Comments]`), at most 20 mentions and 3 attached
>   reports per comment, report ranges of at most 366 days.
> - Permissions: at least view access and never anonymous. Authors edit their own comments. Authors and super users
>   delete; a super user deleting someone else's comment is recorded in the Activity Log (without the text). Writes are
>   POST only. Site isolation everywhere.
> - Lifecycle: site deletion removes conversations. User deletion keeps comments as "Deleted user", also for
>   deletions made while the plugin was deactivated. Owning plugins delete the conversations of deleted objects with
>   `Comments.deleteReferences`.
> - Tests: unit, integration (permission matrix, emails, digest, limits, lifecycle), system (API responses), Vitest,
>   UI (element screenshots).
>
> UI screenshots in this PR were generated locally and need regenerating from CI.
>
> **Decisions for the reviewer**
>
> - **Mention emails are not retried.** They are sent right after the response. If the process dies after the
>   response, or the mail transport fails, the email is lost; the failure is logged. If that isn't acceptable, a retry
>   can be added (for example a flag column on the comment plus the hourly task), or we can discuss it.
> - **Digest timing depends on scheduled tasks.** Watchers get at most one email per conversation per hour, sent by an
>   hourly scheduled task. How often it really runs depends on how scheduled tasks are triggered (cron or
>   browser-triggered archiving), so on some installations the email comes later than hourly.
> - **On mod_php, mention emails are still sent inside the request.** The response can only be completed early with
>   PHP-FPM (`fastcgi_finish_request()`) or LiteSpeed; with Apache's mod_php the user waits for the emails as before.
> - **Edits aren't rate limited.** Edits send no emails (a mention added while editing doesn't notify, see "No mention
>   emails for edits (F-01)" under Decisions), so they're ordinary authenticated writes, like editing annotations or
>   dashboards.
> - **The global rate limit can block posting for everyone.** By default at most 75 comments in 5 minutes and 500 in
>   24 hours on the whole Matomo. A few very active accounts can reach it, and then nobody can post until the window
>   passes. It is configurable in `[Comments]` (0 disables a limit).
