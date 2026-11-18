# Publishing Studio

<!-- prettier-ignore-start -->

Prepare changes to several pages in a workspace, a private draft area, and they stay off the live site until someone publishes them. An editor chooses Save as draft on a page, adds more pages to the same workspace, then submits it for approval. Reviewers compare the draft with the live pages, and a release manager publishes it all at once or picks a time.

After installing, run the publishing studio install command once. It creates three roles for editors, reviewers and release managers, each with permission to view and edit workspaces and to create new ones. Give people the one that fits. Reviewers and release managers get an email when work waits for them, which needs a queue worker, a program on your server that handles background jobs. Timed publishing also needs the Laravel scheduler, which runs timed tasks, running every minute.

Before a release goes out, checks look at the pages. Broken internal links stop it. Missing alt text or SEO details only warn, except that with SEO Checks installed a critical SEO problem stops it too.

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
- **Activity Trail** and Capell Admin **Page History** provide audit and page-level comparison context when the relevant permissions are assigned.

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
2. Set **Approvals required** in the workspace's collapsed **Workflow** section if the default of two levels is unsuitable. The supported range is 1-10.
3. Use **Compare** and **Validate** before submitting. Submission moves the workspace to **In review**, where content is no longer editable through the normal workspace policy.
4. Each **Approve** records the next level of the current review round, and each level needs a different reviewer: an account that has approved this round cannot approve it again. **Request changes** or **Reject** requires a note and returns the workspace to **Open**, where it can be edited. Resubmitting starts a new review round, so every required level must be approved again; approvals from earlier rounds stay in the approval history but no longer count. Once a workspace is approved, or any reviewer has approved or sent back the current round, its content cannot change: the admin editor accepts edits only while the workspace is Open, and the inline editor also accepts edits while it is in review until the first reviewer decision. Requesting review in bulk from **Stale Drafts** submits each workspace in the same way and starts a new round.
5. Publish only after the workspace reaches **Approved**, or schedule it for a future time. Release-workspace readiness reports an empty release, missing approval, an active embargo, a closed release window without bypass permission, URL collisions, stale conflicts, and non-clean error-level checks. The final publish path independently enforces every item in that list except an empty approved workspace, so do not bypass an empty-release readiness result. Accessibility, missing-alt-text, and default SEO findings are warnings; broken internal links are errors unless application configuration changes the check set.

Publishing changes, version creation, and the live-version switch run in one database transaction. A failure before commit leaves the previous live data in place. Successful publishing invalidates the affected frontend cache after the transaction.

## Schedule and recover timed work

- A publish time must be in the future and the workspace must already be Approved or Scheduled. An unpublish time must be later than the publish or published time; an embargo cannot end after the planned publish; and a review reminder must be before publish while the workspace is In review, Approved, or Scheduled.
- The scheduler processes up to 50 due events per run. With the default configuration, ordinary failures are retried up to five total attempts after delays of 1, 5, 15, and 60 minutes. An event left **Executing** is reclaimable after 60 minutes. Large backlogs therefore drain over multiple one-minute runs.
- A closed release window moves the event to the next opening. An active embargo leaves it blocked until a later scheduler run can publish it.
- Scheduled publishes recheck the initiating account at execution. A missing or inactive account, revoked publish access, a missing workspace, or a workspace changed after scheduling produces **Skipped stale** and is not retried automatically. Correct the cause and create a current schedule. Legacy events with no stored actor do not have this reauthorisation check.
- Use **Details** to read the stored failure. **Retry** is available on failed durable events to a user who can publish that workspace and executes immediately. **Recover scheduler** appears when stale Executing events exist; exhausted Failed rows remain available through the Failed filter.
- Automatic unpublish sets `visible_until` on pages from the workspace's published version and invalidates their cache; it does not delete the pages. A release containing a home page cannot be automatically unpublished and will follow the normal failure/retry path.
- Review reminders go only to undecided assigned reviewers. A failed notification is recorded and reported, but the parent reminder event still completes and the delivery is not retried automatically.

Disabling `scheduled_publish_enabled` removes the package's scheduled job. Because the prune schedule is registered after that check, it also prevents the optional automatic prune schedule from being registered.

## Share previews safely

A workspace preview link is a public bearer link: anyone who receives the URL can inspect the unpublished workspace without an admin login until the link or its signed URL expires. The default lifetime is four hours. Preview responses disable public caching, and revocation is checked again on later requests, including navigation using the preview cookie.

Treat the URL as sensitive and revoke it when review ends. The token is encrypted at rest and looked up by a hash, while the admin record retains the issuer, expiry, revocation state, last-access time, and open count. It does not identify anonymous viewers, and the open count is not a count of unique people.

**Extend 24h** changes the stored link expiry without changing the token, but it does not mint a new signed URL. Once the URL's original signature has expired, issue a fresh preview link instead of relying on Extend to revive it.

## Roll back and remove old work

The **Rollback-ready versions** item in Publishing Studio is a recovery queue, not a standalone version-selection screen. Full-release rollback support is permission-gated and immediate when a host exposes the workspace action: it requires confirmation and a reason, targets the published version immediately preceding that workspace's version, and restores the whole registered manifest atomically. Content introduced after the target version is removed. The action refuses an unpublished, already-live, empty, or incomplete target before changing live data.

The package's current Workspace resource lists active states only, so do not assume published workspaces are available there for one-click full-release rollback. Capell Admin **Page History** compares immutable page revisions and offers a permission-controlled, validated Page restore that appends to history. Publishing Studio adds coordinated publishing and full-release recovery on top of that; confirm that your host application exposes the full-release action before relying on Publishing Studio for incident recovery.

Discarding from **Stale Drafts** soft-deletes only Open or In review workspaces and preserves their stored history. The console command `capell:publishing-studio:prune` is a separate destructive cleanup: without IDs it permanently removes Abandoned workspaces and their draft rows, and `--dry-run` reports the targets first. Supplying `--id` bypasses the status filter and can permanently remove a workspace in any state, so resolve and review exact IDs before using it. Automatic pruning is opt-in.

## See the workflow

[Watch the captioned 20-second Publishing Studio workflow proof](https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4), then use the detailed workflow guide for the responsibilities and controls at each stage.

---

For how to use Publishing Studio, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
