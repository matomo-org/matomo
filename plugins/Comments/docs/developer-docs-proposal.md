# Comments plugin: proposed developer.matomo.org changes

Checked: the guides on events (https://developer.matomo.org/guides/events), extensibility points
(https://developer.matomo.org/guides/piwiks-extensibility-points), Vue in depth
(https://developer.matomo.org/guides/in-depth-vue), permissions (https://developer.matomo.org/guides/permissions),
JavaScript and CSS (https://developer.matomo.org/guides/working-with-piwiks-ui) and the API reference.

Already documented automatically, so **not** repeated here: the `@api` class `Piwik\Plugins\Comments\ReferenceType`,
the events `Comments.addReferenceTypes`, `Comments.commentAdded`, `Comments.commentUpdated`, `Comments.commentDeleted`,
`Comments.deleteReferences`, and the `Comments` HTTP API methods (from their docblocks).

## 1. New guide: "Adding comments to your plugin's objects"

Place under *Develop → Extending Matomo* (next to "Extensibility points"). Proposed content:

### When to use it

Your plugin owns objects people may want to discuss (a goal, a funnel, a dashboard, a heatmap…). The Comments
plugin stores the conversation, checks permissions, sends mention and watcher emails and renders the thread. You
register the kind of object and mount one Vue component.

### Step 1: register a reference type

```php
use Piwik\Plugins\Comments\ReferenceType;

class FunnelReferenceType extends ReferenceType
{
    public function getId(): string { return 'funnel'; }   // stored with every comment: never change it

    public function getLabel(): string { return Piwik::translate('Funnels_Funnel'); } // lower case, used in emails

    public function checkAccess(int $idSite, string $referenceId): void
    {
        // view access to the website is already checked; check that the object exists on THIS website
        if (!$this->model->getFunnel($idSite, (int) $referenceId)) {
            throw new \Exception(Piwik::translate('Funnels_FunnelNotFound'));
        }
    }

    public function getTitle(int $idSite, string $referenceId): string { /* the funnel's name */ }

    public function getUrl(int $idSite, string $referenceId): string { /* absolute URL to the funnel's page */ }

    public function isVisibleToUser(int $idSite, string $referenceId, string $login): bool
    {
        // who may get emails about it, besides having view access to the website (checked by Comments)
        return true;
    }

    public function getExistingReferenceIds(int $idSite, array $referenceIds): array
    {
        // see Step 4
        return $this->model->getExistingFunnelIds($idSite, $referenceIds);
    }
}
```

```php
public function registerEvents()
{
    return ['Comments.addReferenceTypes' => 'addCommentReferenceTypes'];
}

public function addCommentReferenceTypes(array &$referenceTypes): void
{
    $referenceTypes[] = new FunnelReferenceType();
}
```

Points to explain in the guide:

- The event is only posted while Comments is activated, so the class is only loaded then: your plugin keeps working
  without Comments.
- `checkAccess()` must confirm that the object belongs to the given website: comments are isolated per website and
  the id comes from the request.
- `getUrl()`: on a page with Matomo's `#?…` hash routing, links to a comment add `comment=<id>` to the hash
  parameters; otherwise `#comment-<id>` is appended. Return the page's URL without either.
- `isVisibleToUser()` is abstract: every type states who may receive emails about an object. Comments has already
  checked that the recipient has view access to the website (read from Matomo's access table). Return `false` when
  the object is restricted further (e.g. visible to its creator only, or gone). It runs without the recipient's
  session, so check stored data, not the current user's permissions. Emails contain the object's title, the comment
  and `[Attached report]` placeholders, never report names or data.
- Reference ids: letters, digits, `_`, `-`, `.`, `:`, at most 100 characters.

### Step 2: show the thread

The Comments Vue module may not be loaded (plugin deactivated), so don't import it statically:

```ts
computed: {
  commentThread() {
    const comments = (window as any).Comments;
    return comments && comments.CommentThread ? markRaw(comments.CommentThread) : null;
  },
},
```

```html
<component
  v-if="commentThread"
  :is="commentThread"
  :site-id="idSite"
  reference-type="funnel"
  :reference-id="funnel.idfunnel"
  :embed-defaults="{ period: 'range', date: '2026-04-29,2026-05-05', segment: '' }"
/>
```

`embed-defaults` (optional) are the period, date and segment the *Attach report* picker starts with; without them it
uses the page's.

### Step 3: react to comments (optional)

Listen to `Comments.commentAdded`, `Comments.commentUpdated` or `Comments.commentDeleted` (e.g. to log activity). The
stored comment's `content` holds mentions as `@[login]` tokens. They are posted after the change was saved; an
exception in your listener is logged and doesn't fail the request. Only new comments and replies send mention emails:
an edit sends none, also for mentions it adds. Don't send them from a `Comments.commentUpdated` listener either:
edits aren't rate limited, so removing and re-adding a mention could send any number of emails.

### Step 4: delete comments when your object is deleted

Post `Comments.deleteReferences` wherever your plugin deletes objects, with the website, your reference type's id and
the deleted ids (strings). Comments deletes the comments, reactions and watches of those conversations in batches and
sends no emails. Your plugin needs no dependency on Comments: while Comments is deactivated nobody listens and the
event does nothing.

```php
public function deleteFunnels(int $idSite, array $idFunnels): void
{
    $this->model->delete($idSite, $idFunnels);

    // in chunks of a few hundred ids
    foreach (array_chunk($idFunnels, 500) as $chunk) {
        Piwik::postEvent('Comments.deleteReferences', [$idSite, 'funnel', array_map('strval', $chunk)]);
    }
}
```

As a safety net (objects deleted while Comments was deactivated, in another request that failed, or by a path that
doesn't post the event), a daily Comments task asks every registered type which objects still exist and deletes the
conversations about the others. Implement `getExistingReferenceIds()` with one query per call; it is called in
batches of up to 500 ids and runs without a user (no permission checks):

```php
public function getExistingReferenceIds(int $idSite, array $referenceIds): array
{
    $ids = array_map('intval', array_filter($referenceIds, 'ctype_digit'));
    if (empty($ids)) {
        return [];
    }
    $rows = Db::fetchAll(
        'SELECT idfunnel FROM ' . Common::prefixTable('funnel') . '
          WHERE idsite = ? AND deleted = 0 AND idfunnel IN (' . implode(',', $ids) . ')',
        [$idSite]
    );

    return array_map('strval', array_column($rows, 'idfunnel'));
}
```

Soft-deleted objects (e.g. `deleted = 1`) count as gone. Return only ids from `$referenceIds`.

### FAQ

**How do I remove comments when an object is deleted?**
Post `Comments.deleteReferences` with `(int $idSite, string $referenceType, array $referenceIds)` where you delete
the objects (Step 4). Implement `getExistingReferenceIds()` too: the daily task then removes conversations about
objects deleted without the event.

**What happens if my plugin is deactivated?**
Your reference type isn't registered, so its conversations aren't shown and can't be changed, and the daily task never
sweeps them: the objects may still exist. When your plugin is activated again, everything is back. Objects your plugin
deleted while Comments itself was deactivated are cleaned up by the daily task once Comments is active again.

**Do I need to handle site or user deletion?**
No. Comments deletes a website's conversations when the website is deleted, and handles user deletion itself
(comments stay as "Deleted user"; reactions and watches go). A daily task applies deletions it missed.

**What if a user is deleted and a new user gets the same login?**
Nothing to do. A login counts as the author, reactor, watcher or mentioned user only if that account registered no
later than the comment, reaction or watch was stored.

## 2. Changes to existing pages

- **Extensibility points** (https://developer.matomo.org/guides/piwiks-extensibility-points): add "Comment
  reference types" to the list of extension points with a link to the new guide.
- **Vue in depth** (https://developer.matomo.org/guides/in-depth-vue): in the section on using components of other
  plugins, add the pattern above (checking `window.<Plugin>` and `markRaw`) for components of a plugin that may be
  deactivated, as an alternative to `useExternalPluginComponent()` when the host must render nothing rather than wait
  for a plugin that is not there.
- **Permissions** (https://developer.matomo.org/guides/permissions): add a note that some features (comments) are
  denied to the anonymous user even with view access, and that plugins should use `Piwik::checkUserIsNotAnonymous()`
  in addition to `checkUserHasViewAccess()` for such features.
- **Sending emails**: there is no guide for plugin emails. Propose a short one covering `Piwik\Mail`,
  `setWrappedHtmlBody()` with a Twig view for Matomo's email layout, `setBodyText()` for the plain-text part,
  switching the `Translator` to the recipient's language (and back) while building the email, and `safeSend()` or a
  try/catch so a mail failure never fails the action. The Comments plugin's `Notifier` is a complete example.
