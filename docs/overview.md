# Publishing Studio

<!-- prettier-ignore-start -->

## What it does for you

Publishing Studio gives your team a controlled way to change live content. Make and stage related edits in a private release workspace, send the workspace through review, then publish it as one release. You can schedule an approved release, share its private preview before it goes live, and restore an earlier published version when a correction is needed.

## Your screens

- **Release workspace**: a private copy of your content where you make and stage changes.
- **Approvals & change requests**: where reviewers approve work, request changes, or reject it; the history records each decision and approval level.
- **Content Scheduler**: where you set when an approved release goes live.
- **Preview links**: shareable previews of a workspace before it publishes.
- **Rollback-ready versions**: earlier published versions you can restore through the release workflow.

## What you can do

- Create a release workspace and make your edits privately.
- Submit a workspace for review.
- Approve a release as a reviewer, or return it to the editor with a change request.
- Schedule an approved release for a future date.
- Share a signed preview link, then extend or revoke it from **Preview links** when needed.
- Roll back a release to an earlier version.

## Where to find it

Open **Publishing Studio** in the admin. Start in a release workspace, then use **Approvals & change requests**, the **Content Scheduler**, and **Rollback-ready versions** as the work moves through review to publish.

## Good to know

- Your changes stay in a private workspace until they are published. Visitors never see the workspace unless they use a valid preview link.
- The approval chain is configurable per workspace and requires two approval levels by default. A rejection or change request returns the workspace to **Open** for further editing.
- A workspace must be approved before it can be scheduled, and scheduling rejects a time in the past. You can reschedule or unschedule it while it is pending.
- Check the release-readiness result before publishing. It blocks an empty or embargoed release, a closed release window (unless the actor may bypass it), URL collisions, stale-workspace conflicts, and failed error-level checks.
- Publishing Studio checks due releases every minute. Keep your application scheduler running; when a scheduled release falls outside a configured release window, it stays scheduled and is moved to the next window instead of publishing immediately.
- Preview links are signed and expire. **Preview links** lets authorised users extend an expiry without changing the URL, or revoke the link immediately.
- Use **Roll back** to restore an earlier published release. Standard Capell Admin Page History remains available for page-level comparison and recovery.

## See the workflow

[Watch the captioned 20-second Publishing Studio workflow proof](https://docs.capell.app/packages/publishing-studio/videos/workflow/publishing-workflow.mp4),
then use the detailed workflow guide for the responsibilities and controls at
each stage.

---

For how to use Publishing Studio, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
