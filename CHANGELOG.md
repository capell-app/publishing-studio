# Changelog

All notable changes to `capell-app/publishing-studio` will be documented in this file.

## Unreleased

- A long review note in the table of workspaces wraps, so the columns after it stay on the screen.
- The calendar in **Content Scheduler** lists its days in order. Before, they stood in no fixed order, and a long calendar could leave out the nearest dates.
- A long description in the table of workspaces wraps, so the menu of each row stays on the screen.
- **Workspaces and approvals** is now two switches: **Changes need approval**, one for each site, and **Workspaces**. Both are off on a new install and stay on where they are used. With both off, nothing of the package shows in the admin except its settings. Needs the Core release with the new Save buttons.
- Somebody who may not publish sends a page or an article for review. Everybody else who may publish on that site is told, opens it with the changes marked, and publishes it or sends it back with a note. **Send back** is beside the line that says who asked, and first behind the arrow of the Publish button. Requests that wait are taken over.
- While a page waits for review, or came back, one box above the form says so, with **See the live page** and, for somebody who may not publish, **Discard**. The author's button reads **Sent for review** until something is changed.
- Until the update has run its migrations, a site works as before: approvals and workspaces stay on where they were on, and pages and lists open. What somebody sends for review then is saved, and Capell asks them to send it again.
- The workspace switcher and its bar are removed. They said that changes went into the workspace, but a save still went live. A page is put into a workspace with **Save to a workspace**, behind the arrow, and preview links work as before.
- A draft in a workspace can be published after the address of its live page changed. Before, the page's own new address was taken for another page's.
- After that publish, the address that was live until then sends visitors to the page's address, as every other changed address does. Before, it said that the page had been removed. An address that another page has by then stays with that page.
- **Save to a workspace** is offered only to somebody who may work in workspaces. Somebody who loses that right while the window is open is told so, and what they typed stays. Before, pressing it ended in a page that said they had no access.
- A page that waits in a workspace no longer says that it has no address.
- A copy that a publish replaced stays in the bin while its page or article is live, and Capell says why. Before, restoring it could leave two live copies, and the next publish stopped.
- Going forward again to a release that removed a page takes the page off the site. Before, it stayed live.
- **Publish** on a workspace that is held back until a date says so. Before, it ended in a server error.
- Only pages can wait in a workspace. The Workspaces screen, its setting and **Save to a workspace** on an article or event now say so. Before, the button was missing there without a word.
- A section that is drafted, published or rolled back waits its turn before it takes a place among the sections, as a page does. Before, somebody who added or moved a section at that moment could stop the publish, or end up with the same place.
- **Publish** on a draft of a page quotes the advice that setup wrote on it, when the draft still shows it, before visitors can read it. **Publish** and **Schedule** on a workspace do the same, and name the pages when there are several. You can still go on.
- Rolling back is refused, in words, when another release went live while the window that asks you to confirm was open. Before, it quietly took that newer release off the site.
- An import adds pages to its workspace only while that is open. Importing the same file again puts what is missing into a new workspace with its own approval.
- Who may approve is asked of the role model that the application uses.
- A schedule that the publish checks would stop is refused at once, with what is wrong and a link to each page. Before, it was accepted and then never went live. **Publish now** says the same in place of a server error.
- When a scheduled publish fails, the person who scheduled it is told once, by mail and in the bell. The Workspaces list says **Did not go live** with the reason and offers **Try again**. Before, it went on saying **Scheduled** and nobody was told.
- When pages could not be taken off the site at their end date, the person who set the date is told once.
- The end date of a workspace takes only the pages off the site that this workspace published. Before, it went by the list of everything that was live at that publish: it refused because of a home page that was not in the workspace, or, on an installation with no home page, took every page of every site offline. A page that was published again or rolled back since stays online. When Capell does not know which pages the workspace published, it takes none off and says so.
- With HTML Cache installed, visitors no longer get the stored copy of a page after its end date.
- A page that is in the bin at the end date of its workspace gets that date too. Restored later, or brought back by a rollback, it is no longer online without an end date.
- The end date of a workspace that was published on schedule is carried out. Publishing had made the scheduler skip it, so the pages stayed online.
- When the end date passes before a missed publish is tried again, you can set a later one and then choose **Try again**.
- A scheduled publish that went live counts as done when only a later step fails, such as clearing stored pages. Before, the scheduler tried it again and logged an error each time.
- A workspace whose end date has passed is no longer published by a late schedule.
- Rolling back a release, going forward to one again and undoing one now need the right to do so on every site that changes. The window names the sites that change, or says that every site can change when something they share changes too. Where the right is missing, the button is gone and the screen says why.
- The notice about pages that wait in a workspace no longer breaks the lists and forms of articles and events. It looked for them among the pages.
- When two people publish at the same moment and the database lets only one through, the other is told that nothing was published and can try again. Before, that ended in a server error.
- When a page's draft copy goes live from a workspace, the unpublished changes that people share on the live page stay with that page. Whoever opens the page is asked about them. Needs the Core release that keeps one draft for each page.
- Inside an application's own panel, the people who work on a site are told again when its pages are published. Nobody was, because the pages had already left the workspace by then.
- Starting a page draft, publishing it and rolling it back now wait their turn with everybody else who creates, moves or deletes pages. Two people doing this at the same moment could give pages the same place in the page tree. Publishing never places a page beneath a page of another site, and a draft never starts under a parent the page no longer has. This needs the Core release that has `capell:repair-page-tree`; with an older Core nothing changes.
- While **Workspaces** is off, an import no longer makes a workspace. Nobody could open that workspace, so its pages were out of reach. They now go straight to Pages, and pages that are published in the file are live at once.
- A finished import names the workspace its pages wait in and leads to it. You can check, submit, approve and publish the workspace on that screen, with the same rights as in the Workspaces list.
- **Pages** names new pages that wait in a workspace, with a link to it.
- The screen that compares a workspace with the live site no longer fails in a development environment when a page in it has a web address.
- Saving a page clears the merge history once the page is saved, so people who save at the same moment no longer wait for each other.
- A workspace that was made without approval settings can be edited again. Its form now shows the number of approvals such a workspace needs, and asks for a number when the field is cleared.
- A workspace needs one approval unless somebody sets another number. That holds for existing workspaces that never had a number too; a number that was set stays. A site with one owner could never publish a workspace, because two people had to approve it. A workspace that already has one approval asks for **Approve** once more to finish.
- Nobody approves their own workspace while somebody else on the site may do it. Whoever made the workspace or sent it for approval can approve it when nobody else may, and the screen says so. This holds for administrators as well. The draft of a single page stays as it was: whoever may publish the page may approve it.
- The message after an approval says how many are still needed and from whom. It read "Workspace approved." while the workspace could not be published yet. **Sign-offs** shows the same to everybody who waits.
- An import by command makes its workspace for the person named with `--actor-id` or `--actor`. A command signs nobody in, so a WordPress import was refused for everybody. Somebody who may not create workspaces is still refused, in one sentence.
- **Save to a workspace** is offered only while you edit a page. Articles and events showed it too, and there it ended in a server error.
- A process that runs `migrate` by itself knows the workspace columns it has just added. Before, it could show the copies in every workspace as if they were live, until it ended.
- The Activity Trail turns round when you sort it by time. The person column no longer offers sorting, which ended in a server error.
- An import that updates a page writes to a full copy of it in the draft, as the page editor does. A page whose settings had changed could not be updated in a draft, and new tags and pictures of an otherwise unchanged page went live at once. The checks before publishing now cover such a page too.
- After you discard the draft of an import, you can import the same file again. The discarded draft used to keep its addresses, so its pages were skipped every time.
- **Needs approval** on the dashboard lists the pages and articles sent for review while workspaces are off. It was empty.
- With workspaces on, an article sent for review is on **Needs approval** beside the workspaces, and under **Articles and other content waiting for review** on the Page review queue. Open it from there to publish it.
- An **Editor** and an **Administrator** can open the Page review queue from the start. Updating gives them the permission once, so one you take away stays away.
- A picture added to a page's draft copy waits with the copy, and goes live only when somebody who may publish the page publishes it.
- On MySQL, rolling back a layout also brings back the order of its areas. Needs the Core release that stores that order.
- A package can decide what becomes of its own page setting when a draft or an earlier release goes live, with the new `SettlesSettingsBetweenCopies` contract. Changing such a setting on the live page does not hold open drafts back. SEO Suite uses it to keep a page left out of the AI files.
- A page's draft starts with the items placed on that page, so its editor and preview show them, and publishing it puts live what the author left in the draft. Items used to be missing from the draft, and one removed or reordered there came back when it was published. If someone changed or removed an item on the live page after the draft was started, Publish names the page and asks first; an item added there since is kept. A draft started before this release has no items of its own, and still takes over the ones on the live page.
- Publishing a draft of a layout now changes the layout that pages use. It used to put a second layout with the same key live, which no page used. The live-change check, rollback and roll forward cover layouts too, also when somebody saves the layout during the publish.
- Publishing, rolling back, repairing and starting a draft first lock every copy of the page, as saving its items does. An item added to the live page at that moment is published or refused with a message, where it used to be lost. A draft of a page that was replaced or saved after it was opened is refused in the same way.
- The question before replacing live changes says what differs: the page settings, text, layout or items on the page. The messages no longer promise a choice to keep the live version. To keep it, cancel and copy its changes into the draft.
- Deleting or pruning a workspace removes the items its page drafts had, with their pictures. A restored draft starts again with the items that are live then. A draft that cannot be started leaves no workspace behind.
- Needs Layout Builder 1.0.67 or later where Layout Builder is installed, so update the two together. An earlier one cannot copy the pictures of the items in a draft, and leaves the items out of the draft's page history. A draft begun before that update still publishes with the live items.
- Checking whether a draft can be published no longer clears page caches.
- `EntityRollbackAction` replaces the live copy of a record. After several releases it could take an older copy for the live one and leave the record live twice.
- If somebody agreed to replace a live change, and another change is saved before the publish replaces it, Publish asks again. That newer change used to be lost.
- New for packages: `RecordRule::updatesLive()`, `RecordReference::comparedBy()`, `RecordReference::copiedToDraft(onlyWhenHeard: true)` and the events `capell.references-copied: <table>`, `capell.references-publishing: <table>` and `capell.references-discarding: <table>`.
- With the Core release that shortens the admin menu, Publishing studio is listed on the Settings screen.
- A menu, page text or shared layout somebody saves while a release is being published or rolled back is kept. The publish used to write back the text it had read earlier, so their save was lost without a message.
- The calendar feed and the **Merge history** dashboard widget no longer fail on the second view within five minutes under Laravel's default cache setting (`cache.serializable_classes` set to `false`).
- Publishing now counts the words of a page or section towards the live-change check. If they were changed on the live site after the draft was started, Publish names what changed and asks before replacing it, on the Workspaces screen and on the page itself. A draft started before this release has no recorded words, so it is judged by when the live words were last changed.
- Publishing a draft, approving inline words and rolling back a version now clear the stored HTML Cache pages that show the changed records, in every language and on every site that uses them, and the page's own address. They also tell Core's page cache about published and replaced records that are not pages, such as sections and their words.
- The Workspaces screen opens when Filament Peek is not installed; it leaves out the Peek preview button.
- A draft can be published after another workspace has published. It used to be refused for good with "Rebase before publishing"; now only changes to the draft's own records stop it, and the person can choose to replace them. Words edited inline follow their page onto its newer published copy.
- A scheduled publish that finds changed live content stops once and emails the person who scheduled it, instead of failing five times without telling anyone.
- When the page editor refuses to save, because the page was saved somewhere else since, saving to a workspace or sending for review stops there. Nothing is staged, and what you typed stays in the form.
- **Save to a workspace** on a page that already has changes in another workspace names that workspace and keeps what you typed. It ended in a server error and left an empty workspace. A page with a mistake in it leaves no empty workspace either.
- Publishing, rolling back and rolling forward now keep everything that refers to a page, section, article or event on its live copy: items placed only on a page, tags, menus, child pages, event dates and bookings, and ids kept inside JSON. Each record type registers one rule that lists them.
- Publishing an event's or article's draft replaces the live one, instead of leaving a second one live without its words and address.
- Rolling forward after a rollback leaves one live copy, not two, and rolling back an inline edit brings the old words back.
- Rolling back and forward again leaves a page one live address. It could bring back the address a release had replaced beside the new one, and a later publish then failed.
- A draft can move a page or section to another parent, or to the top, and a draft that says nothing about the parent keeps it. Publishing such a draft used to fail, or moved the page to the top.
- Going back to a release and forward again shows each release's own pictures, tags, page-only items, terms and role limits. A tag, role limit, term, picture or address removed in a draft stays removed when it is published.
- Rolling back to a release that an older version published works when the page kept its address. It used to fail on the address.
- A page can be restored after it is deleted when a release had replaced its address with the same one. It used to be blocked by its own old address. The repair command does the same for pages deleted before the upgrade.
- The first release of a page can be undone from its **Version history**. It goes back to what was live just before it. Where that is not known, or undoing it would take a page off the site or bring back a deleted one, it is refused and the screen says why.
- New command `capell:publishing-studio:repair-copies` (`--dry-run` to look first) repairs copies and links that older versions left wrong. Run it once after upgrading. It reports what it cannot tell and leaves it alone.
- The publish checks now warn about a link in the text of a planned page that leads nowhere on the site, and name the page and the address. Before, the check looked in a place where Capell keeps no text, so it never found one. It stops neither a publish nor a schedule, so a release that was scheduled before this update goes live as planned. A link to a page, a page planned in another workspace, a redirect, a route of the application, a file or another site passes, in small or capital letters.
- The checks for missing alt text and for links that nobody can read now warn about the text of a planned page, in each language. They looked in the same wrong place and never warned. They do not stop a publish.
- For packages: `WorkspaceRegistry::register()` takes a `rule:`. A type registered without one still moves the shared references, but not columns only it is referred to by.
- **Recent merges** on the dashboard no longer fails on its second visit when the cache does not store classes.
- A visitor holding a preview link's cookie is never given the HTML cache's stored copy of a page type shared with other sessions, such as the Sitemap, so they keep seeing the draft.
- The "Show Publishing Studio user details" switch is removed. While workspaces and approvals are on, user records always show the workspace and approval summaries and the Publishing Studio relation managers. A site that had switched the panel off will see it after upgrading; a settings migration deletes the stored value.
- The workspace switcher moves from the admin header into the Tools menu: Published site and each open, in-review or approved workspace are rows there, with Manage workspaces for users who may create them. The header keeps only Preview site, Search, Tools and the user menu. Sites can switch the rows off under Admin settings → Admin header ("Published site"). Requires `capell-app/admin` 1.0.92 or later.

### 2026-06-05

#### Changed

- Declared the real package settings class, settings migration, and full package-owned storage table set in `capell.json` so Diagnostics and marketplace metadata match the installed surfaces.
- Moved the load-test draftable fixture into production autoload under `src/Support/LoadTesting`, keeping the advertised `load-testing` capability reachable outside the test suite.

### 2026-06-03

#### Changed

- Rewrote the marketplace summary, package description, and `composer.json` description to lead with the review-first value proposition rather than a flat feature list.
- Expanded `marketplace.screenshots` from a single extension card to the desktop and mobile heroes plus the editorial timeline, draft workspace, review/approval, preview-link, scheduled-publishing, and stale-draft workflow captures.

#### Fixed

- Replaced the stubbed `PublishingStudioHealthCheck` (which asserted nothing despite being declared a `critical` health check) with a real probe. It now verifies the workflow, revision, and scheduler storage tables exist and that at least one publish-readiness check is configured and resolvable, so a silent no-op publish-gating install is surfaced by Diagnostics. Added pass and fail coverage.

### Earlier

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
