<?php

namespace App\Modules\Complaints\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** Pièces jointes d'une réclamation : mêmes règles pour le joueur et pour l'équipe (contrat V2-G04). */
trait ValidatesAttachments
{
    /** @return array<string, list<mixed>> */
    private function attachmentRules(): array
    {
        return [
            'attachments' => ['nullable', 'array', 'max:'.(int) config('complaints.max_attachments')],
            'attachments.*' => [
                'file',
                'extensions:'.implode(',', config('complaints.attachment_extensions')),
                // Type lu dans le contenu du fichier : une page HTML renommée en .png est refusée.
                'mimetypes:'.implode(',', config('complaints.attachment_mime_types')),
                'max:'.(int) config('complaints.max_file_kilobytes'),
            ],
        ];
    }

    /** @return list<UploadedFile> */
    private function uploads(Request $request): array
    {
        return array_values(array_filter((array) $request->file('attachments', []), fn ($f) => $f instanceof UploadedFile));
    }

    /** @return array<string, string> en-têtes d'une pièce servie déchiffrée, jamais mise en cache */
    private function attachmentHeaders(string $mimeType, string $filename): array
    {
        return [
            'Content-Type' => $mimeType,
            // Nom avec accents encodé (RFC 6266), avec une version ASCII pour les anciens navigateurs.
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $filename, Str::ascii($filename)),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
