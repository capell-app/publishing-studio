<?php

declare(strict_types=1);

return [
    'actions' => [
        'approve' => 'Approve',
        'approve_description' => 'Signs the page off. It stays unpublished until someone publishes it.',
        'request_changes' => 'Request changes',
        'request_changes_note' => 'What needs to change?',
        'request_changes_note_help' => 'The author sees this note on the page.',
        'submit' => 'Submit for review',
        'submit_description' => 'Sends this page to a reviewer. You can keep editing, but it will not go live until it is approved and published.',
    ],
    'notifications' => [
        'in_another_workspace' => 'This page already has changes in another workspace',
        'in_another_workspace_body' => 'They are in “:workspace”, and a page can be in one workspace at a time. Save there, or publish or discard those changes first. What you typed is still here.',
        'words_in_this_workspace' => '“:workspace” already has another version of this page',
        'words_in_this_workspace_body' => 'This form shows the live page and would replace the version in the workspace. Open that version and go on there. What you typed is still here.',
        'open_in_workspace' => 'Open it there',
        'approved' => 'Page approved. Publish it when you are ready.',
        'changes_requested' => 'Changes requested. The author can see your note.',
        'not_allowed' => 'You cannot do this to the page. Ask someone who can publish it.',
        'not_in_review' => 'This page is no longer in review, so nothing was changed.',
        'submitted' => 'Page sent for review.',
        'wider_workspace' => 'These changes are part of a wider workspace',
        'wider_workspace_body' => 'They are in “:workspace”, which goes to review as a whole. Submit it from Publishing Studio.',
    ],
    'queue' => [
        'empty' => 'No pages are waiting for review',
        'navigation' => 'Page review queue',
        'other_description' => 'Open one to publish it or send it back.',
        'other_title' => 'Pages and articles waiting for review',
        'subheading' => 'Pages submitted for review on the sites you can publish to. Approve a page or send it back with a note.',
        'submitted_at' => 'Submitted',
        'title' => 'Page review queue',
    ],
];
