# Publishing Studio

<!-- prettier-ignore-start -->

Prepare changes to several pages in a workspace, a private draft area, and they stay off the live site until someone publishes them. An editor chooses Save to a workspace on a page, adds more pages to the same workspace, then submits it for approval. Reviewers compare the draft with the live pages, and a release manager publishes it all at once or picks a time.

After installing, run the publishing studio install command once. It creates three roles for editors, reviewers and release managers, each with permission to view and edit workspaces and to create new ones. Give people the one that fits. Reviewers and release managers get an email when work waits for them, which needs a queue worker, a program on your server that handles background jobs. Timed publishing also needs the Laravel scheduler, which runs timed tasks, running every minute.

Before a release goes out, checks look at the pages. Broken internal links, missing alt text or missing SEO details only warn, except that with SEO Checks installed a critical SEO problem stops it.

To show a client the draft, create a preview link that works without a login for four hours. Whoever opens it sees the draft with a small bottom-right bar that names the workspace and has an Exit link.

## What it does for you

Publishing Studio adds a review-first release workflow for Capell Pages: work in an isolated workspace, assign a reviewer, approve the change, schedule or publish it atomically, inspect activity history, and recover a previous release. Capell Pages are the supported launch scope. Custom draftable models use an extension contract and are not part of the supported launch scope.

The package keeps coordinated Page changes away from the live site until they have passed review and are published as one versioned release. Editors work in a release workspace, reviewers compare and approve the staged changes, and release managers can publish immediately or schedule the approved workspace. Approval, activity, preview, scheduler, version, and revision history remain available for later investigation.

## Where to work

- **Publishing Studio** is the command centre for open drafts, review work, schedules, publishing risks, history, and recovery queues.
- **Workspaces** lists active workspaces under **Open**, **In review**, **Approved**, and **Scheduled** tabs. Workspace actions include compare, validate, submit, approve, request changes, reject, schedule, preview, and publish when the current state and permissions allow them.
- **Content Scheduler** shows page visibility dates and durable workspace events. Use its **Failed**, **Stuck**, and **Blocked** quick filters when a timed action has not completed.
- **Preview Links** shows the workspace, issuer, expiry, status, and open count for links already issued from a workspace.
- **Stale Drafts** lists Open or In review workspaces untouched for at least 14 days by default. You can change the threshold, request review in bulk, or discard eligible drafts.
- **Activity Trail** and the page editor's **History** (in the **Publish** panel) provide audit and page-level comparison context when the relevant permissions are assigned.

## Set up access and background work

The normal package installation publishes and runs the migrations, then creates three additive roles:

- `workspace_editor` can submit work and open the Publishing Studio and Stale Drafts pages.
- `workspace_reviewer` also receives `approve_workspace`, which covers approval, rejection, and change requests.
- `workspace_release_manager` also receives publish, rollback, release-window bypass, and Content Scheduler permissions.

Each of these roles also receives the Shield **Workspace** view-any, view, create and update permissions, so a reviewer-only account can open the workspace it is asked to approve. Site access and the workspace status still limit what each account sees and changes. Delete is not granted; assign it separately. Upgrading installs these record permissions on the existing roles once, through a migration. `View:ActivityTrailPage` is also separate from the default roles.

For site-restricted administrators, a workspace containing pages is visible only when every page in it belongs to one of their assigned sites. Workspaces with no page rows are not site-scoped, so their visibility depends on the Workspace and workflow permissions.

Publish checks, release windows, scheduler retry limits, pruning, and the preview home route are application configuration under `capell.publishing-studio`; the package Settings screen only controls the optional user-resource bridge. Release windows and automatic pruning are disabled by default. If you use any timed publish, unpublish, or reminder, keep both the Laravel scheduler and a queue worker running: the every-minute scheduler dispatches a queued job rather than publishing inline.

## Run a release through review

1. Create a release workspace and make the related edits while it is **Open**. Live rows are not replaced at this stage.
2. Set **Approvals required** in the workspace's collapsed **Workflow** section if the default of one sign-off is unsuitable. The supported range is 1-10, and a number that was set before stays.
3. Use **Compare** and **Validate** before submitting. Submission moves the workspace to **In review**, where content is no longer editable through the normal workspace policy.
4. Each **Approve** records the next level of the current review round, and each level needs a different reviewer: an account that has approved this round cannot approve it again. Whoever made the workspace or sent it for approval can approve it only when nobody else may, so one person can run a site alone. The message after **Submit** and **Approve** names who is still needed, and **Sign-offs** shows the same to everybody else. **Request changes** or **Reject** requires a note and returns the workspace to **Open**, where it can be edited. Resubmitting starts a new review round, so every required level must be approved again; approvals from earlier rounds stay in the approval history but no longer count. Once a workspace is approved, or any reviewer has approved or sent back the current round, its content cannot change: the admin editor accepts edits only while the workspace is Open, and the inline editor also accepts edits while it is in review until the first reviewer decision. Requesting review in bulk from **Stale Drafts** submits each workspace in the same way and starts a new round.
5. Publish only after the workspace reaches **Approved**, or schedule it for a future time. Release-workspace readiness reports an empty release, missing approval, an active embargo, a closed release window without bypass permission, URL collisions, stale conflicts, and non-clean error-level checks. The final publish path independently enforces every item in that list except an empty approved workspace, so do not bypass an empty-release readiness result. Accessibility, missing-alt-text, and default SEO findings are warnings; broken internal links are errors unless application configuration changes the check set.

Publishing changes, version creation, and the live-version switch run in one database transaction. A failure before commit leaves the previous live data in place. Successful publishing invalidates the affected frontend cache after the transaction.

If the live fields or words of a record in the workspace were changed after its draft was started, publishing stops before anything is overwritten. **Publish**, on the Workspaces screen and on the page itself, names what changed and offers **Replace the live changes with this draft**. To keep the live changes, cancel and copy them into the draft first. Another workspace publishing first does not hold up a draft unless it changed one of the draft's own records. A scheduled publish cannot make that choice: it stops as **Skipped stale**, is not retried, and emails the person who scheduled it. They choose **Cancel schedule** and then **Publish**.

## Schedule and recover timed work

- A publish time must be in the future and the workspace must already be Approved or Scheduled. An unpublish time must be later than the publish or published time; an embargo cannot end after the planned publish; and a review reminder must be before publish while the workspace is In review, Approved, or Scheduled.
- Scheduling runs the publish checks first. When one of them would stop the publish, the schedule is refused with what is wrong and a link to each page concerned.
- When the date comes, the person who scheduled it must still hold the right to publish on the site the pages are on, whichever site anybody has open. Without it nothing goes live. They are told, and so is whoever made the workspace. An end date that was set still takes the pages off the site.
- When a scheduled publish fails all the same, the person who scheduled it is told by mail and in the bell, once for each schedule and not once for each attempt. The Workspaces list then says **Did not go live** with the reason, in place of **Scheduled**. **Try again** there publishes the workspace now, after the same checks. A publish that waits for the release window or an embargo still reads **Scheduled**. One that the scheduler never took up reads **Did not go live** after five minutes.
- The scheduler processes up to 50 due events per run. With the default configuration, ordinary failures are retried up to five total attempts after delays of 1, 5, 15, and 60 minutes. An event left **Executing** is reclaimable after 60 minutes. Large backlogs therefore drain over multiple one-minute runs.
- A closed release window moves the event to the next opening. An active embargo leaves it blocked until a later scheduler run can publish it.
- Scheduled publishes recheck the initiating account at execution. A missing or inactive account, revoked publish access, a missing workspace, a workspace changed after scheduling, or live content changed since its draft was started produces **Skipped stale** and is not retried automatically. Correct the cause, then choose **Try again**. A publish whose unpublish time has passed as well is not carried out. Legacy events with no stored actor do not have this reauthorisation check.
- Use **Details** to read the stored failure. **Retry** is available on failed durable events to a user who can publish that workspace and executes immediately. **Recover scheduler** appears when stale Executing events exist; exhausted Failed rows remain available through the Failed filter.
- Automatic unpublish sets `visible_until` on the pages this workspace published and invalidates their cache; it does not delete the pages. With HTML Cache installed, their stored copies are cleared too. Other pages stay online, and so does a page that was published again or rolled back since. This workspace's own copy of such a page, or of one in the bin, gets the end date as well: to have it online again after a restore or a rollback, remove the date on the page. A page whose words another workspace published on their own is still this workspace's page and goes offline with it. A workspace that published a home page itself cannot be automatically unpublished, and neither can one for which Capell has no record of the pages it published. Both follow the normal failure/retry path and take nothing offline. The person who set the time is told once, by mail and in the bell, that the pages are still online.
- Review reminders go only to undecided assigned reviewers. A failed notification is recorded and reported, but the parent reminder event still completes and the delivery is not retried automatically.

Disabling `scheduled_publish_enabled` removes the package's scheduled job. Because the prune schedule is registered after that check, it also prevents the optional automatic prune schedule from being registered.

## Share previews safely

A workspace preview link is a public bearer link: anyone who receives the URL can inspect the unpublished workspace without an admin login until the link or its signed URL expires. The default lifetime is four hours. Preview responses disable public caching, and revocation is checked again on later requests, including navigation using the preview cookie.

Treat the URL as sensitive and revoke it when review ends. The token is encrypted at rest and looked up by a hash, while the admin record retains the issuer, expiry, revocation state, last-access time, and open count. It does not identify anonymous viewers, and the open count is not a count of unique people.

**Extend 24h** gives the stored link 24 more hours and shows a renewed URL in its confirmation: copy that one and share it. The URL you shared before keeps its own end time. Whoever opens a link that ran out or was revoked reads that it no longer works.

## Roll back and remove old work

The **Rollback-ready versions** item in Publishing Studio is a recovery queue, not a standalone version-selection screen. Full-release rollback support is permission-gated and immediate when a host exposes the workspace action: it requires confirmation and a reason, targets the published version immediately preceding that workspace's version, and restores the whole registered manifest atomically. Content introduced after the target version is removed. A release covers every site, so a person can roll back only when they may do so on each site that would change; the window names those sites, and otherwise says why there is no button. The action refuses an unpublished, already-live, empty, or incomplete target before changing live data.

The package's current Workspace resource lists active states only, so do not assume published workspaces are available there for one-click full-release rollback. **History**, in the **Publish** panel of the page editor, compares a page's saved versions and offers a permission-controlled, validated Page restore that appends to history. Publishing Studio adds coordinated publishing and full-release recovery on top of that; confirm that your host application exposes the full-release action before relying on Publishing Studio for incident recovery.

After upgrading, run the console command `capell:publishing-studio:repair-copies` with `--dry-run`, then again without `--dry-run`. Older versions gave a replicated section, article or event the same identity as its original, and could leave links at a copy that a publish had replaced. The command gives copies their own identity and moves those links, using only what the release history proves. It lists every record it cannot settle and leaves it unchanged. It can be stopped and run again at any time.

Discarding from **Stale Drafts** soft-deletes only Open or In review workspaces and preserves their stored history. The console command `capell:publishing-studio:prune` is a separate destructive cleanup: without IDs it permanently removes Abandoned workspaces and their draft rows, and `--dry-run` reports the targets first. Supplying `--id` bypasses the status filter and can permanently remove a workspace in any state, so resolve and review exact IDs before using it. Automatic pruning is opt-in.

## See the workflow

[Watch the captioned 20-second Publishing Studio workflow proof](https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4), then use the detailed workflow guide for the responsibilities and controls at each stage.

---

For how to use Publishing Studio, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
