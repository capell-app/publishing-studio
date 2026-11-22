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
        'approved' => 'Page approved. Publish it when you are ready.',
        'changes_requested' => 'Changes requested. The author can see your note.',
        'not_allowed' => 'You cannot do this to the page. Ask someone who can publish it.',
        'not_in_review' => 'This page is no longer in review, so nothing was changed.',
        'submitted' => 'Page sent for review.',
    ],
    'queue' => [
        'empty' => 'No pages are waiting for review',
        'empty_description' => 'Pages that editors submit for review on your sites appear here.',
        'navigation' => 'Page review queue',
        'subheading' => 'Pages submitted for review on the sites you can publish to. Approve a page or send it back with a note.',
        'submitted_at' => 'Submitted',
        'title' => 'Page review queue',
    ],
];
