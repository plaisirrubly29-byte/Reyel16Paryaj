<?php

/*
| KYC — vérification d'identité (V2-C03). Le joueur envoie une pièce d'identité et un selfie ; un administrateur
| habilité valide (kyc.approve) ou refuse avec motif (kyc.reject). Décision D-09 : KYC avant l'argent réel.
*/

return [

    // Disque privé (config/filesystems.php) : fichiers chiffrés par l'application (APP_KEY), jamais servis en direct.
    'disk' => env('KYC_DISK', 'kyc'),

    // Dépôts libres jusqu'à ce cumul (10 000,00 HTG) ; au-delà, KYC validé exigé (si deposits_require_kyc).
    'deposit_threshold_minor' => (int) env('KYC_DEPOSIT_THRESHOLD_MINOR', 10_000_00),

    // KYC exigé au-delà du seuil de dépôts. false : le KYC reste proposé pour vérifier un compte, sans jamais bloquer un
    // dépôt (choix de Rubly du 2026-11-30, comme PAYMENTS_WITHDRAWALS_REQUIRE_KYC pour les retraits).
    'deposits_require_kyc' => (bool) env('KYC_REQUIRED_FOR_DEPOSITS', true),

    // Fichiers envoyés : photos (ou PDF pour la pièce), 5 Mo au plus chacun.
    'max_file_kilobytes' => 5_120,
    'document_mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
    'selfie_mimes' => ['jpg', 'jpeg', 'png', 'webp'],

];
