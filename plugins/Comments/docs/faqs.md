# Comments & discussion: FAQs for matomo.org

For the content editor. Part 1 is new FAQs to publish when the feature ships (Matomo 6.1). Part 2 lists existing
matomo.org pages that should change, with the suggested text. Feature names follow the UI: the section is called
**Comments & discussion** and appears on the pages of the items that can be discussed.

Searches done on matomo.org (December 2026): comments, annotations, collaboration, email notifications, user
permissions, roles, scheduled email reports. No existing page covers comments.

---

## Part 1: new FAQs

### How do I mention a teammate?

Type `@` followed by the first letters of their username and pick them from the list (use the arrow keys and Enter,
or click). You can also click **@ Mention**. Mentioned users get an email with your comment and a link to it.

You can only mention users who have access to the website. Typing the name of someone without access leaves it as
plain text, and they don't get an email.

You can mention at most 20 people in one comment. Once you have, Matomo stops suggesting people and tells you why.

### How do I attach a report or KPI to a comment?

Click **Attach report**, search for a report and choose it:

- A report without a dimension, such as *Visits Summary*, is attached as a **KPI**: one metric with its value, a
  sparkline and the change compared to the previous period.
- A report with a dimension, such as *Countries*, is attached as a **table** of its top rows (1 to 10, 5 by default).

The period, date and segment start from the item you're discussing; you can change them before attaching. A live
preview shows the report as it will appear; **Attach** is available once the preview has loaded. You can
attach up to 3 reports to one comment. Each attachment has an **Open report** link to the full report.

An attached report keeps its own segment: it shows the same data whatever segment is selected on the page you're
looking at.

Attached reports always show live data for the dates chosen when the comment was posted, with the permissions of the
person looking at them. If someone can't see a report (no access, report removed, segment no longer valid), they see
"This report is not available" instead; the rest of the comment still shows.

### Can I edit or delete my comment?

Yes. Click **Edit** under your comment to change its text, then **Save** (or Esc to cancel). Edited comments show
*(edited)*; hover it to see when. Editing sends no emails, also when you add an @mention (see *Does editing a comment
to add a mention notify that person?*).

Click **Delete** to remove your comment. If it has replies, it's replaced by "This comment was deleted" so the replies
keep their context. Super users can delete any comment; with the Activity Log plugin, deleting someone else's comment
is recorded there (who deleted whose comment, and in which conversation, never the text). A deleted comment's text is
removed from the database. Nobody can edit someone else's comment.

### Does editing a comment to add a mention notify that person?

No. A mention you add while editing shows as a mention, but the person doesn't get an email and doesn't start
watching the conversation. While you edit, Matomo reminds you: "Mentions added while editing don't send a
notification. Post a reply to notify someone." To notify someone you forgot to mention, post a reply that mentions
them.

This keeps comment emails within the posting limits (see *Why can't I post a comment right now?*): edits aren't
limited, so they don't send emails.

### How do reactions work?

Click the smiley button under a comment and choose 👍 ❤️ 😄 🎉 or 👀. Click a reaction again to remove yours. Hover
a reaction to see who reacted (the first 10 names, then "and N others"). Reactions don't send emails.

### How do I get notified about new comments? (watching)

Click the **bell** icon in the *Comments & discussion* header to watch the conversation. You then get an email about
new comments and replies, at most one per conversation per hour (see *When do I get emails about comments?*). Click
the bell again to stop watching.

You start watching automatically when you post a comment or reply, or when someone mentions you in a new comment or
reply (not by editing), unless you stopped
watching that conversation before.

Every email has a **Stop watching this conversation** link. After logging in, confirm and you won't get emails about
that conversation anymore.

Emails show the comment's text. Attached reports appear as *[Attached report]*: open the conversation to see them with
your own permissions.

### When do I get emails about comments?

- **When someone mentions you:** right away. You get an email as soon as the comment or reply is posted. A mention
  added by editing a comment sends no email.
- **In conversations you're watching:** at most once an hour per conversation. Matomo collects the new comments and
  replies and sends you one email per conversation, listing up to 5 of them (oldest first) and how many more there
  are. If there's only one new comment for you, you get an email about that comment.

Your own comments and comments that mention you are not included (you got the mention email; a comment edited to
mention you before the hourly email is left out too, although editing sent no email), and you never
get an email about a comment that was deleted in the meantime, or about a conversation you can no longer see. Edits
and reactions don't send emails. Emails are written in the language set in your personal settings. Matomo must be
able to send emails (see *How do I configure Matomo to send emails?*).

On Matomo On-Premise, the hourly emails are sent by Matomo's scheduled tasks, so they depend on how those run (a cron
job for archiving, or browser-triggered archiving). Without regular traffic or a cron job, they can come later than
hourly.

### Who can see comments?

Users with at least *view* access to the website, including super users. If someone's access to the website is
removed, they no longer see its comments or get emails about them; the comments they wrote stay. If a user is
deleted, their comments stay and show "Deleted user" as the author.

When a website is deleted, all its comments are deleted too. When the item a conversation is about is deleted, its
comments are deleted as well.

If a user is deleted and a new user later gets the same login, the new user is not the author of the old comments and
doesn't inherit reactions, watching or mentions.

### What happens to what I'm typing if the list reloads?

It stays. Changing the sort order or a failed reload keeps the comment or reply you're writing, including attached
reports, as long as the page stays open. A link to a comment (for example from an email) opens the part of the
conversation that contains it, however long the conversation is.

### Why can't I post a comment right now?

To protect against floods and runaway scripts, each user can post a limited number of comments and replies in a
short time. By default that's 25 within 5 minutes and 150 within 24 hours, counted across all websites. Deleted
comments still count. When you reach a limit, Matomo shows a message under the text box and keeps what you wrote,
including attached reports:

- "You've posted a lot of comments in a short time. Please wait a few minutes and try again.": wait a few minutes,
  then click **Post comment** again.
- "You've reached the daily limit for posting comments. Please try again tomorrow.": you can post again once your
  oldest comment of the last 24 hours is older than 24 hours.

Editing your comments and reacting with emoji are not limited. If you regularly hit a limit, ask your Matomo
administrator; on Matomo On-Premise the limits can be changed (see the next question).

### Why can't anyone post comments right now?

Besides the limits per person, there's a limit for everyone on your Matomo together: by default 75 comments within 5
minutes and 500 within 24 hours, replies included. It protects your Matomo from floods, for example from a script
using several accounts. When it's reached, everyone sees "Too many comments are being posted on this Matomo right
now. Please try again in a few minutes." under the text box, and what they wrote is kept. Posting works again as soon
as fewer comments were posted in the window.

On Matomo On-Premise, a super user can change or turn off this limit in `config/config.ini.php`:

```ini
[Comments]
rate_limit_global_burst_comments = 75
rate_limit_global_burst_seconds = 300
rate_limit_global_daily_comments = 500
rate_limit_global_daily_seconds = 86400
```

These are the defaults; `0` as a number of comments turns that limit off.

### How do I change the comment rate limits?

On Matomo On-Premise, a super user with access to the server can change them in `config/config.ini.php`. Add a
`[Comments]` section with the values you want:

```ini
[Comments]
; at most this many comments and replies per user within rate_limit_burst_seconds
rate_limit_burst_comments = 25
rate_limit_burst_seconds = 300
; at most this many within rate_limit_daily_seconds
rate_limit_daily_comments = 150
rate_limit_daily_seconds = 86400
```

These are the defaults. Set `rate_limit_burst_comments` or `rate_limit_daily_comments` to `0` to turn that limit off.
The limits for everyone together are explained in *Why can't anyone post comments right now?*.
The limits apply to every user, super users included, so raise or turn them off if a script posts comments through
the API. On Matomo Cloud the defaults apply.

### Why can't I attach a report for a long date range?

An attached report can cover at most one year (366 days). Reports for longer ranges are slow to compute, and every
person who opens the conversation loads the attached reports again. When you choose a longer range in **Attach
report**, Matomo explains this and keeps the previous dates; choose a shorter range, or a month or year period
instead. Reports attached for a longer range before this limit existed show "This report is not available".

### Can I turn comments off?

Yes. A super user can deactivate the **Comments** plugin under *Administration → System → Plugins*. The
*Comments & discussion* section then disappears; everything else keeps working. Comments are kept and come back if the plugin
is activated again.

---

## Part 2: existing pages that need changes

### 1. Create and edit annotations
URL: https://matomo.org/faq/general/create-and-manage-annotations/

Add at the end:

> **Annotations or comments?** Annotations mark a date on evolution graphs (for example a campaign launch) for
> everyone looking at the website's reports. To discuss a specific finding with your team, use **Comments &
> discussion**: you can mention teammates, attach reports, and get emails about replies. See the *Comments &
> discussion* FAQs.

### 2. User Roles in Matomo
URL: https://matomo.org/faq/general/user-roles-in-matomo/

In the *View* role description, add:

> Users with the View role can also read and write comments, mention teammates, react and watch
> conversations. They can edit and delete only their own comments.

In the *Superuser* description, add:

> Super users can delete any comment.

### 3. What is the 'view' permission in Matomo?
URL: https://matomo.org/faq/general/faq_70/

Add:

> With view access you can also take part in *Comments & discussion*: read, post, reply, react, watch
> conversations and mention other users who have access to the website.

### 4. What is the 'write' permission in Matomo?
URL: https://matomo.org/faq/general/faq_26910/

Add:

> The write permission does not change what you can do with comments: anyone with view access can comment, and only
> the author (or a super user, for deleting) can change a comment.

### 5. What is the 'admin' permission in Matomo?
URL: https://matomo.org/faq/general/faq_69/

Add:

> Admins can't edit or delete other users' comments; only super users can delete them.

### 6. Manage users
URL: https://matomo.org/faq/general/manage-users/

In the section about removing access and deleting users, add:

> When you remove a user's access to a website, they stop seeing its comments and stop getting comment emails for it.
> Their comments stay. When you delete a user, their comments stay and show "Deleted user"; their reactions and
> watched conversations are removed.

### 7. How do I prevent Matomo from sending any email (staging)?
URL: https://matomo.org/faq/how-to/how-do-i-prevent-matomo-from-sending-any-email-when-testing-matomo-on-a-staging-non-prod-environment/

In the list of emails Matomo sends, add:

> Comment emails (mentions and new comments in watched conversations).

### 8. Schedule Reports user guide
URL: https://matomo.org/guide/manage-matomo/email-reports/

Add a short "See also":

> To discuss a specific change with your team, use **Comments & discussion**: mentioned teammates get
> an email with a link straight to the comment.
