<?php

declare(strict_types=1);

return [
    'actions' => [
        'cancel' => 'Abbrechen',
        'close' => 'Schließen',
        'details' => 'Details',
        'manage' => 'Zeitplaner',
        'retry' => 'Erneut versuchen',
    ],
    'calendar' => [
        'empty' => 'Keine anstehenden geplanten Inhalte.',
        'heading' => 'Kalenderansicht',
    ],
    'descriptions' => [
        'page_publish' => 'Die Seite wird sichtbar.',
        'page_unpublish' => 'Die Seite ist nicht mehr sichtbar.',
        'workspace_embargo' => 'Der Arbeitsbereich wird bis zum Ende der Sperrfrist zurückgehalten.',
        'workspace_publish' => 'Der Arbeitsbereich ist zur Veröffentlichung geplant.',
        'workspace_review_reminder' => 'Die Erinnerung an die Prüfung des Arbeitsbereichs ist fällig.',
        'workspace_unpublish' => 'Die öffentliche Sichtbarkeit des Arbeitsbereichs läuft automatisch ab.',
    ],
    'empty' => [
        'description' => 'Keine geplanten Veröffentlichungen entsprechen den aktuellen Filtern.',
        'heading' => 'Keine geplanten Veröffentlichungen gefunden',
    ],
    'delivery_states' => [
        'completed' => 'Abgeschlossen',
        'escalated' => 'Eskaliert',
        'failed' => 'Fehlgeschlagen',
        'pending' => 'Ausstehend',
        'reassigned' => 'Neu zugewiesen',
        'sent' => 'Gesendet',
        'snoozed' => 'Zurückgestellt',
    ],
    'event_types' => [
        'embargo' => 'Sperrfrist',
        'publish' => 'Veröffentlichen',
        'review_reminder' => 'Prüferinnerung',
        'unpublish' => 'Veröffentlichung aufheben',
    ],
    'failures' => [
        'stale_execution' => 'Der vorherige Zeitplaner-Worker hat keinen Fortschritt mehr gemeldet.',
    ],
    'fields' => [
        'embargo_until' => 'Sperrfrist bis',
        'review_reminder_at' => 'Prüferinnerung am',
        'takedown_reminder_at' => 'Erinnerung an die Depublizierung am',
        'unpublish_at' => 'Veröffentlichung aufheben am',
        'unpublish_at_help' => 'Beendet die öffentliche Sichtbarkeit zu diesem Zeitpunkt. Inhalte und Revisionen bleiben im Admin-Bereich verfügbar.',
    ],
    'filters' => [
        'event_type' => 'Ereignis',
        'quick' => 'Schnellfilter',
        'source' => 'Quelle',
        'state' => 'Status',
    ],
    'health' => [
        'blocked' => 'Blockiert',
        'failed' => 'Fehlgeschlagen',
    ],
    'missing_workspace' => 'Arbeitsbereich fehlt',
    'quick_filters' => [
        'automatic_unpublishes' => 'Automatische Depublizierungen',
        'blocked' => 'Blockiert',
        'failed' => 'Fehlgeschlagen',
        'next_7_days' => 'Nächste 7 Tage',
        'review_reminders_due' => 'Fällige Prüferinnerungen',
        'today' => 'Heute',
    ],
    'navigation' => [
        'label' => 'Inhaltsplaner',
    ],
    'notifications' => [
        'cancelled' => 'Zeitplaner-Ereignis abgebrochen',
        'retry_failed' => 'Wiederholung des Zeitplaner-Ereignisses fehlgeschlagen',
        'retry_succeeded' => 'Wiederholung des Zeitplaner-Ereignisses abgeschlossen',
        'review_reminder_body' => 'Der Arbeitsbereich „:workspace“ wartet auf Ihre Prüfung.',
        'review_reminder_subject' => 'Prüferinnerung: :workspace',
        'updated' => 'Zeitplaner aktualisiert',
        'validation_failed' => 'Validierung des Zeitplaners fehlgeschlagen',
    ],
    'sources' => [
        'page' => 'Seite',
        'workspace' => 'Arbeitsbereich',
    ],
    'status' => [
        'page_scheduled' => 'Geplant',
    ],
    'states' => [
        'cancelled' => 'Abgebrochen',
        'executed' => 'Ausgeführt',
        'executing' => 'Wird ausgeführt',
        'failed' => 'Fehlgeschlagen',
        'scheduled' => 'Geplant',
        'skipped_embargo' => 'Durch Sperrfrist blockiert',
        'skipped_release_window' => 'Durch Veröffentlichungsfenster blockiert',
        'skipped_stale' => 'Veraltet übersprungen',
    ],
    'subheading' => 'Die geplante Veröffentlichung verwaltet Veröffentlichungsfenster und Prüferinnerungen.',
    'table' => [
        'description' => 'Beschreibung',
        'event_type' => 'Ereignis',
        'failure' => 'Fehler',
        'scheduled_for' => 'Geplant für',
        'source' => 'Quelle',
        'timezone' => 'Zeitzone',
    ],
    'title' => 'Inhaltsplaner',
    'validation' => [
        'embargo_before_publish' => 'Das Datum der Sperrfrist darf nicht nach dem Veröffentlichungsdatum liegen.',
        'homepage_unpublish_blocked' => 'Der Arbeitsbereich enthält eine Startseite, daher ist die automatische Aufhebung der Veröffentlichung blockiert.',
        'invalid_date' => 'Das Datum für :field ist ungültig.',
        'publish_future' => 'Das Veröffentlichungsdatum muss in der Zukunft liegen.',
        'publish_status' => 'Der Arbeitsbereich muss genehmigt sein, bevor er zur Veröffentlichung geplant werden kann.',
        'review_before_publish' => 'Die Prüferinnerung muss vor dem Veröffentlichungsdatum liegen.',
        'review_status' => 'Prüferinnerungen können nur für prüfbare Arbeitsbereiche festgelegt werden.',
        'unpublish_after_publish' => 'Das Datum zur Aufhebung der Veröffentlichung muss nach dem Veröffentlichungsdatum liegen.',
    ],
];
