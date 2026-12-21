<?php

return [
    'upload_failed' => [
        'subject' => ':app Sicherung: Upload per WebDAV fehlgeschlagen',
        'body' => "Die Sicherung :path wurde lokal erstellt, konnte aber auch nach mehreren Versuchen nicht auf den WebDAV-Speicher hochgeladen werden:\n\n:error",
    ],
    'backup_failed' => [
        'subject' => ':app Sicherung: fehlgeschlagen',
        'body' => "Die Sicherung konnte nicht erstellt werden:\n\n:error",
    ],
    'aborted' => [
        'subject' => ':app Sicherung: abgebrochen',
        'body' => "Die Sicherung vom :started wurde unerwartet beendet (Schritt: :phase). Sie wird nicht automatisch neu gestartet.\n\nMögliche Ursachen: Der Server hat den Prozess beendet (Laufzeit, Speicher) oder wurde neu gestartet.",
    ],
    'stale' => [
        'subject' => ':app Sicherung: keine aktuelle Sicherung',
        'body' => "Seit mehr als :hours Stunden ist keine vollständige Sicherung angekommen.\n\nLetzte vollständige Sicherung: :last",
    ],
    'rotation_failed' => [
        'subject' => ':app Sicherung: Rotation auf dem WebDAV-Speicher fehlgeschlagen',
        'body' => "Die Sicherung wurde hochgeladen, aber das Einsortieren und Löschen alter Sicherungen auf dem WebDAV-Speicher ist fehlgeschlagen. Der nächste Versuch folgt nach dem nächsten Upload.\n\n:error",
    ],
    'never' => 'noch keine',
    'already_running' => 'Es läuft bereits eine Sicherung.',
    'process_died' => 'Der Prozess wurde unerwartet beendet.',
    'upload_interrupted' => 'Der Upload wurde unterbrochen.',
    'phases' => [
        'preparing' => 'Vorbereitung',
        'dumping' => 'Datenbank sichern',
        'zipping' => 'Zip erstellen',
        'storing' => 'Zip ablegen',
    ],
    'readme' => [
        'app' => 'Anwendung',
        'type' => 'Inhalt',
        'created' => 'Erstellt',
        'by' => 'Ausgelöst von',
        'comment' => 'Kommentar',
    ],
];
