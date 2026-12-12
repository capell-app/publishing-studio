<?php

declare(strict_types=1);

return [
    'actions' => [
        'approve' => 'Freigeben',
        'approve_description' => 'Gibt die Seite frei. Sie bleibt unveröffentlicht, bis jemand sie veröffentlicht.',
        'request_changes' => 'Änderungen anfordern',
        'request_changes_note' => 'Was muss geändert werden?',
        'request_changes_note_help' => 'Die Autorin oder der Autor sieht diese Notiz auf der Seite.',
        'submit' => 'Zur Prüfung einreichen',
        'submit_description' => 'Sendet diese Seite an eine Prüferin oder einen Prüfer. Sie können weiter bearbeiten, aber die Seite geht erst nach Freigabe und Veröffentlichung live.',
    ],
    'notifications' => [
        'already_staged' => 'Für diese Seite warten bereits Änderungen auf Prüfung',
        'already_staged_body' => 'Sie liegen in „:workspace“, das gerade geprüft wird oder für Sie nicht zugänglich ist. Öffnen Sie diese Änderungen oder bitten Sie eine Prüferin oder einen Prüfer, die Prüfung zuerst abzuschließen.',
        'staged' => 'Änderungen zur Prüfung gespeichert',
        'staged_body' => 'Besucher sehen die Seite weiterhin wie bisher. Bearbeiten Sie hier weiter und reichen Sie die Änderungen dann zur Prüfung ein.',
        'approved' => 'Seite freigegeben. Veröffentlichen Sie sie, wenn Sie bereit sind.',
        'changes_requested' => 'Änderungen angefordert. Die Autorin oder der Autor sieht Ihre Notiz.',
        'not_allowed' => 'Sie können das mit dieser Seite nicht tun. Bitten Sie jemanden, der sie veröffentlichen darf.',
        'not_in_review' => 'Diese Seite ist nicht mehr in der Prüfung, daher wurde nichts geändert.',
        'submitted' => 'Seite zur Prüfung eingereicht.',
        'wider_workspace' => 'Diese Änderungen gehören zu einem größeren Arbeitsbereich',
        'wider_workspace_body' => 'Sie liegen in „:workspace“, der als Ganzes geprüft wird. Reichen Sie ihn in Publishing Studio ein.',
    ],
    'queue' => [
        'empty' => 'Keine Seiten warten auf Prüfung',
        'navigation' => 'Prüfwarteschlange für Seiten',
        'subheading' => 'Seiten, die auf den Websites zur Prüfung eingereicht wurden, für die Sie veröffentlichen dürfen. Geben Sie eine Seite frei oder senden Sie sie mit einer Notiz zurück.',
        'submitted_at' => 'Eingereicht',
        'title' => 'Prüfwarteschlange für Seiten',
    ],
];
