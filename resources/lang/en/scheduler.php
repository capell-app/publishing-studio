<?php

declare(strict_types=1);

return [
    'actions' => [
        'cancel' => 'Cancel',
        'close' => 'Close',
        'details' => 'Details',
        'manage' => 'Scheduler',
        'retry' => 'Retry',
    ],
    'calendar' => [
        'empty' => 'No upcoming scheduled content.',
        'heading' => 'Calendar View',
    ],
    'descriptions' => [
        'page_publish' => 'Page becomes visible.',
        'page_unpublish' => 'Page stops being visible.',
        'workspace_embargo' => 'Workspace is held until the embargo lifts.',
        'workspace_publish' => 'Workspace is scheduled for publication.',
        'workspace_review_reminder' => 'Workspace review reminder is due.',
        'workspace_unpublish' => 'Workspace public visibility expires automatically.',
    ],
    'empty' => [
        'description' => 'No scheduled publishing work matches the current filters.',
        'heading' => 'No scheduled publishing work found',
    ],
    'delivery_states' => [
        'completed' => 'Completed',
        'escalated' => 'Escalated',
        'failed' => 'Failed',
        'pending' => 'Pending',
        'reassigned' => 'Reassigned',
        'sent' => 'Sent',
        'snoozed' => 'Snoozed',
    ],
    'event_types' => [
        'embargo' => 'Embargo',
        'publish' => 'Publish',
        'review_reminder' => 'Review Reminder',
        'unpublish' => 'Unpublish',
    ],
    'failures' => [
        'stale_execution' => 'The previous scheduler worker stopped reporting progress.',
    ],
    'fields' => [
        'embargo_until' => 'Embargo Until',
        'review_reminder_at' => 'Review Reminder At',
        'takedown_reminder_at' => 'Takedown Reminder At',
        'unpublish_at' => 'Unpublish At',
        'unpublish_at_help' => 'Expires public visibility at this time. Content and revisions remain available in admin.',
    ],
    'filters' => [
        'event_type' => 'Event',
        'quick' => 'Quick Filter',
        'source' => 'Source',
        'state' => 'State',
    ],
    'health' => [
        'blocked' => 'Blocked',
        'failed' => 'Failed',
    ],
    'missing_workspace' => 'Missing workspace',
    'quick_filters' => [
        'automatic_unpublishes' => 'Automatic unpublishes',
        'blocked' => 'Blocked',
        'failed' => 'Failed',
        'next_7_days' => 'Next 7 days',
        'review_reminders_due' => 'Review reminders due',
        'today' => 'Today',
    ],
    'navigation' => [
        'label' => 'Content Scheduler',
    ],
    'notifications' => [
        'cancelled' => 'Scheduler event cancelled',
        'retry_failed' => 'Scheduler event retry failed',
        'retry_succeeded' => 'Scheduler event retry completed',
        'review_reminder_body' => 'The workspace ":workspace" is waiting for your review.',
        'review_reminder_subject' => 'Review reminder: :workspace',
        'updated' => 'Scheduler updated',
        'validation_failed' => 'Scheduler validation failed',
    ],
    'sources' => [
        'page' => 'Page',
        'workspace' => 'Workspace',
    ],
    'status' => [
        'page_scheduled' => 'Scheduled',
    ],
    'states' => [
        'cancelled' => 'Cancelled',
        'executed' => 'Executed',
        'executing' => 'Executing',
        'failed' => 'Failed',
        'scheduled' => 'Scheduled',
        'skipped_embargo' => 'Blocked by embargo',
        'skipped_release_window' => 'Blocked by release window',
        'skipped_stale' => 'Skipped stale',
    ],
    'subheading' => 'Scheduled publishing manages release windows and review reminders.',
    'table' => [
        'description' => 'Description',
        'event_type' => 'Event',
        'failure' => 'Failure',
        'scheduled_for' => 'Scheduled For',
        'source' => 'Source',
        'timezone' => 'Timezone',
    ],
    'title' => 'Content Scheduler',
    'validation' => [
        'embargo_before_publish' => 'The embargo date must not be after the publish date.',
        'homepage_unpublish_blocked' => 'The workspace includes a homepage, so automatic unpublish is blocked.',
        'invalid_date' => 'The :field date is invalid.',
        'publish_future' => 'Publish date must be in the future.',
        'publish_status' => 'Workspace must be approved before it can be scheduled for publishing.',
        'review_before_publish' => 'Review reminder must be before the publish date.',
        'review_status' => 'Review reminders can only be set on reviewable workspaces.',
        'unpublish_after_publish' => 'Unpublish date must be after the publish date.',
    ],
];
