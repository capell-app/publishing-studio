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
        'in_another_workspace' => 'Diese Seite hat bereits Änderungen in einem anderen Arbeitsbereich',
        'in_another_workspace_body' => 'Sie liegen in „:workspace“, und eine Seite kann nur in einem Arbeitsbereich gleichzeitig sein. Speichern Sie dort, oder veröffentlichen oder verwerfen Sie diese Änderungen zuerst. Ihre Eingaben sind noch hier.',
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
        'other_description' => 'Öffnen Sie einen Eintrag, um ihn zu veröffentlichen oder zurückzugeben.',
        'other_title' => 'Seiten und Artikel, die auf Prüfung warten',
        'subheading' => 'Seiten, die auf den Websites zur Prüfung eingereicht wurden, für die Sie veröffentlichen dürfen. Geben Sie eine Seite frei oder senden Sie sie mit einer Notiz zurück.',
        'submitted_at' => 'Eingereicht',
        'title' => 'Prüfwarteschlange für Seiten',
    ],
];
