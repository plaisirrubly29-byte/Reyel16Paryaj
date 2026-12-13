<?php

/*
| Notifications joueur (V2-E04, décision D-15). Chaque événement crée une notification dans la messagerie du site,
| toujours ; puis, selon les choix du joueur, un e-mail (et plus tard un SMS). Contrat : docs/api/openapi.yaml, tag
| Notifications.
*/

return [

    // Durée de conservation dans la messagerie, puis suppression automatique (model:prune, chaque jour).
    'retention_days' => (int) env('NOTIFICATIONS_RETENTION_DAYS', 90),

    // E-mails : envoyés en file d'attente, seulement à une adresse confirmée (V2-C02). Tant qu'aucun prestataire
    // n'est configuré (MAIL_MAILER=log), ils restent dans le journal : ce réglage permet de les couper tout à fait.
    'email_enabled' => (bool) env('NOTIFICATIONS_EMAIL', true),

    // SMS : pas encore de prestataire (V2-C01, Twilio). Tant que false, aucun SMS ne part et sms_available est false.
    'sms_enabled' => (bool) env('NOTIFICATIONS_SMS', false),

];
