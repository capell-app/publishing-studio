Prepare changes to several pages in a workspace, a private draft area, and they stay off the live site until someone publishes them. An editor chooses Save to a workspace on a page, adds more pages to the same workspace, then submits it for approval. Reviewers compare the draft with the live pages, and a release manager publishes it all at once or picks a time.

After installing, run the publishing studio install command once. It creates three roles for editors, reviewers and release managers, each with permission to view and edit workspaces and to create new ones. Give people the one that fits. Reviewers and release managers get an email when work waits for them, which needs a queue worker, a program on your server that handles background jobs. Timed publishing also needs the Laravel scheduler, which runs timed tasks, running every minute.

Before a release goes out, checks look at the pages. Broken internal links, missing alt text or missing SEO details only warn, except that with SEO Checks installed a critical SEO problem stops it.

To show a client the draft, create a preview link that works without a login for four hours. Whoever opens it sees the draft with a small bottom-right bar that names the workspace and has an Exit link.
