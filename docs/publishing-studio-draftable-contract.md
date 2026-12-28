# Custom draftable model extension contract

Publishing Studio’s supported launch scope is Capell Pages. Custom draftable models are an extension contract for package and application developers; they are not part of Publishing Studio’s supported launch scope or its buyer-facing Pages workflow promise.

An extension may register a compatible model with `WorkspaceRegistry` when it implements the existing workspace draft contract and supplies the required cloning, comparison, validation, publishing, cache invalidation, and recovery behaviour. Registration is opt-in. Publishing Studio does not discover arbitrary Eloquent models or promise that registering a class makes its workflow production-ready.

## What happens to links

A draft is a second row with the same `uuid` as the live one. Publishing puts the draft's row live and takes the old one off, so everything that referred to the old row has to follow. Each type says how when it registers:

```php
WorkspaceRegistry::register(Event::class, rule: RecordRule::replacesLive(
    references: [RecordReference::linkColumn('event_occurrences', 'event_id')],
    jsonKeys: ['event_id', 'event_ids'],
));
```

There are four kinds of reference:

| Kind    | Example                                                        | Publish                                                                                                                          | Rollback and roll forward                                  |
| ------- | -------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------- |
| Link    | A menu item, a section placed on a page, a child page's parent | Follows the live copy. If the new copy already has the same link, the one visitors see now is kept and the other row is deleted. | Follows the restored copy, in the same way.                |
| Content | Items placed only on this page, tags, pictures                 | Goes with the record, unless the draft has its own in that place or removed it.                                                  | Each copy gets back exactly what it had when it left live. |
| JSON    | A page id inside a menu's items                                | Rewritten.                                                                                                                       | Rewritten.                                                 |
| Stays   | Activity history, edit locks                                   | Never moved. The rule says why.                                                                                                  | Never moved.                                               |

Content that is only a choice, such as tags, roles and terms, is marked `->copiedToDraft()`: a new draft gets rows of its own, so one the author removes stays removed. The items placed on a page are copied in the same way. They have an order and settings to edit, so they are also marked `->comparedBy('order', 'meta')`: if someone changed or removed one on the live page after the draft was started, publishing asks before it replaces that. An item added to the live page since is kept beside the draft's own. They have pictures of their own as well, which only their package can copy, so they say `copiedToDraft(onlyWhenHeard: true)`: when nothing listens for `capell.references-copied: widget_assets`, the draft gets no copies and the live items go with the page. Pictures have files, so a page's draft starts without them; removing one on the live page's form and saving that as a draft is noted instead. A type whose drafts copy everything lists it in `copiedWithDraft`.

Each release notes in its manifest what every copy it took off live had. That is what a rollback or roll forward gives back. A copy that an older version replaced has no note, and still has its own content. Content added on the live site since stays live.

Pages and sections are numbered again from their parents after each publish and rollback. A draft that says nothing about its parent keeps the live one.

Starting, scheduling or discarding a draft moves nothing else. A replicated record gets a `uuid` of its own, so nothing moves to it either.

`RecordReferences` lists the columns that can refer to any type, by type and id. A package adds its own with `RecordReferences::register()`. A column that refers to one type only goes in that type's rule. A type that is part of another record, as words are part of a page, says `belongsToAnother: true`; it is published and rolled back after the record it belongs to, whatever order the packages registered in. Use `RecordRule::updatesLive()` for a type that many records use by id and that has no `uuid`, such as a layout: publishing writes the draft's values to the live row, which keeps its id, and removes the draft's row. A rollback writes back what the live row said while the release was live. Use `RecordRule::goesLiveBeside()` for a type whose drafts cannot say which live row they came from: the old row stays live.

Rows are moved without model events. For each table changed, `capell.references-moved: <table>` is dispatched inside the transaction with the ids of the changed rows. It is a plain event name, so a package can listen without depending on Publishing Studio. Clear caches from it after commit.

Three more events are dispatched for rows a draft gets a copy of. `capell.references-copied: <table>` has the id of each copy by the id of its source, for a package that has to copy what belongs to the row, such as an item's own pictures. It is dispatched inside the transaction: copy rows there, and files after commit. `capell.references-publishing: <table>` has the ids of a draft's copies before its publish starts, for finishing such work. Throw to stop the publish. `capell.references-discarding: <table>` has the ids of a draft's copies just before they are deleted with the draft.

Everything that writes what is placed on a record takes the same locks in the same order: the live release, the layouts, every copy of the record by id, then its rows. `RecordLocks` does that for a publish, a roll back, a repair and a new draft. It must run before the transaction reads anything, or MySQL shows the rows as they were before the wait. A package that saves such rows itself locks the record's row first, then checks that the record is still live, and refuses when it was replaced. Layout Builder does this in `PageItemsLock`.

If two live records share a `uuid` and nothing stored says which one a draft came from, publishing stops with `IndistinguishableRecordsException` and changes nothing.

## Before supporting a model

Before supporting a custom draftable model, the extension owner must prove:

- live records remain unchanged while a workspace is open or in review;
- workspace reads and writes are correctly scoped;
- review, readiness, schedule, publish, and recovery Actions handle the model;
- atomic publication and cache invalidation cover every public surface it affects;
- public output exposes no workspace, authoring, permission, field-path, record-ID, or signed-preview metadata; and
- package-local tests cover conflicts, rollback, removal, and retained data.

The internal generic registry remains available so repeated paid-customer demand can be implemented without replacing the workflow engine. It is extensibility machinery, not a default product claim.
