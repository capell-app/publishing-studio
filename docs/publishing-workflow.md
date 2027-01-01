# Publishing Studio publishing workflow

This focused guide extends [Overview](overview.md) for the PublishingStudio package.

## Purpose

PublishingStudio controls Capell's editorial timeline for Draftable records: preview, compare, comment, assign reviewers, approve, validate, schedule, publish, restore, and rollback. It is the paid workflow layer for teams that want content history, readiness checks, and safe publishing without editing live records directly.

Release Workspaces are the campaign-shaped form of the same workflow: editors group coordinated changes, preview the workspace, compare it with live, collect approvals, schedule the release, and publish the workspace atomically.

## Workflow

1. Create a draft workspace or page draft.
2. Preview the draft through signed preview links, managed preview-link records, or the frontend preview banner.
3. Compare the draft against the live version and resolve field comments.
4. Assign reviewers, request review, and collect submit, approve, reject, or request-changes decisions.
5. Run dry-run validation and readiness checks for accessibility, links, alt text, SEO meta, stale workspace state, URL collisions, and release-window rules.
6. Publish immediately, schedule the release, set unpublish dates, add embargo windows, add review reminders, or request changes.
7. Watch stale drafts and activity history so unresolved work stays visible.
8. Use version history, entity restore, rollback, and rollback reporting when a published version needs to move back.

## Included Package Surfaces

- WorkspaceResource for draft publishing-studio, status, compare, approve, schedule, validate, preview, publish, and rollback actions.
- CompareVersionPage for field/media/URL/layout diff, comments, dry-run validation, and readiness context.
- PreviewLinkResource for preview link expiry, revocation, access counts, and issued-by context.
- ScheduledPublishingPage for scheduled releases, embargoes, unpublish dates, and review reminders.
- StaleDraftsPage for old draft cleanup and review nudges.
- ActivityTrailPage and widgets for audit-friendly workflow history.
- PageVersionHistoryPage for revisions, published versions, rollback lineage, and restore context.
- Migration Assistant owns the recovery-center page import workflow; Publishing Studio contributes workspace staging, context, and URL-collision adapters.

## Gates

- `submit_workspace`
- `approve_workspace`
- `publish_workspace`
- `rollback_workspace`
- `publish_outside_release_window`

## Approvals

Two switches in the settings of Publishing Studio decide what people see. Both are off on a new install, and with both off the admin shows nothing of the package but these settings, and **Send for review** to somebody who may edit but not publish.

- **Changes need approval** is there once for each site. Somebody who may edit but not publish a page or an article gets **Send for review** as the main button, also while the switch is off. **Save draft** is behind the arrow beside it.
- **Workspaces** lets people collect the changes to several pages and publish them together.

An update keeps both on where the earlier switch, Workspaces and approvals, was on. Where it was off, approvals stay on only for a site with a page or an article that waits for review or was sent back.

**Send for review** saves first. What visitors see does not change: changes to a live page are kept in its draft. Everybody who may publish on that site is told, except the sender, and the page is listed under Needs approval on the dashboard. Whoever opens it sees who sent it and what changes, and chooses **Publish**, or **Send back** with a short note. **Send back** is beside the line that says who asked, and first behind the arrow of the Publish button. One decision is enough, and nobody decides about a change of their own. The author is told, and sees the note on the page.

While it waits, the author's button is dim and says **Sent for review**. It is **Send for review** again as soon as something is changed, also a picture, a tag or a choice from a list. The box above the form has **See the live page**, and **Discard** for somebody who may not publish.

**History** on the form lists the approvals above the versions: who sent it for review, who sent it back with which note, and who approved it, newest first. Publishing it, or giving it a date, is the approval. The list shows to everybody who may change the page, while **Changes need approval** is on for its site. Turned off, the list is hidden; turned on again, it is back. When an author changes what was approved for a date, the date is taken away and it is sent for review again. The entries are part of the activity log and go when that is cleared.

The request ends when the draft is published or discarded, or when a page that was not live is published or gets a date, also from a workspace. When a copy from a workspace takes the place of the page, the request goes with it. A page in the bin keeps its request; one deleted for good loses it. A duplicate starts without one. Requests that wait stay in view after approvals are switched off.

The server checks each step again: only somebody who may edit the page sends it, only somebody who may publish it on that site sends it back. Publishing checks that the page is still the one you opened. When somebody else changed it after it was sent, the box above the form names them.

### Copies made before

Reviews of a live page used to work on a copy of the page in a workspace of its own. Such copies stay, with workspaces on or off. Their editor offers Submit for review, Approve, Request changes and Publish as before, and Page review lists the ones that wait. New changes to the page go into its draft and leave the copy alone.

Install creates two roles. `page_contributor` can open, edit and submit pages but not publish them. `page_reviewer` has the same access plus the page `Publish` permission and the Page review list, which needs `View:PageReviewQueuePage`. Permission names follow your Shield configuration.

## Draftable Contract

- Draft/publish models must implement the Capell Draftable contract.
- Models must be registered for workspace copy-on-write behaviour.
- Package integrations should use PublishingStudio actions instead of writing live rows directly.

## Annotated Workflow Screenshots

These screenshots are generated from the package's screenshot fixtures, and the
captioned 20-second workflow proof is composed from those same generated
screenshots.

<video controls preload="metadata" width="1280">
  <source src="https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4" type="video/mp4" />
  <track kind="captions" src="https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.srt" srclang="en" label="English" default />
  <a href="https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4">Watch the Publishing Studio workflow proof</a>.
</video>

Read the [captions](https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.srt)
without video, or inspect the [proof manifest](https://docs.capell.app/packages/publishing-studio/videos/workflow/manifest.json)
for capture source, duration, and redaction review. The evidence supports the
automated workflow tests; it does not replace them.

### 1. Workflow Dashboard

The publishing workflow page is the shared command centre for open drafts,
review pressure, scheduled releases, and stale work.

![Workflow dashboard](screenshots/editorial-timeline-dashboard.png)

The main dashboard also shows a "Waiting for your review" tile to people who can
approve workspaces. It counts the workspaces in review that still need your
sign-off and opens the workflow list filtered to that same queue, so the number
and the list always match. It is not labelled "In review" because that would
count every workspace in review, including ones you have already signed off,
and the list it opens would show a different number. The tile is hidden when
workspaces are turned off or you cannot approve them.

### 2. Editor Responsibility

Editors own draft changes and submit the workspace for approval. Draft content
stays isolated from the live page until a release action runs.

![Editor responsibility](screenshots/editor-responsibility.png)

### 3. Reviewer Responsibility

Reviewers approve, reject, or request changes. Approval unlocks release controls
but does not publish content by itself.

![Approval history for review decisions](screenshots/approval-history.png)

### 4. Preview Links

Signed preview links let stakeholders inspect draft content before it becomes
live. Expiry and revocation stay visible in the admin.

![Preview links](screenshots/preview-link-management.png)

### 5. Scheduled Publishing

Release managers can schedule, reschedule, or unschedule an approved workspace.
The scheduler publishes only when the release time has elapsed.
A schedule that the publish checks would stop is refused with the reasons.
When a scheduled publish fails, the person who scheduled it is told once, and
the workspace reads **Did not go live** with the reason and **Try again**.

Cancelling a schedule retains its history. Choosing the same time again creates
a new event for that explicit scheduling decision; repeating a save does not
duplicate completed work. Routine reconciliation preserves retry deadlines,
failure diagnostics and exhausted attempts. Exhausted events require the
authorised **Retry** action in Scheduled Publishing.

![Scheduled publishing](screenshots/scheduled-publishing.png)

### 6. Stale Draft Cleanup

The stale-drafts view highlights unfinished work that needs review, cleanup, or
a fresh publishing decision.

![Stale draft cleanup](screenshots/stale-drafts.png)
