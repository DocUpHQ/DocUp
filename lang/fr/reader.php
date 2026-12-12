<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
| §9.5.3 — the French reader-facing pages and chrome. See lang/en/reader.php
| for how these files are chosen.
*/

return [
    'not_found' => [
        'title' => 'Page introuvable',
        'heading' => 'Cette page n’existe pas ici',
        'body' => 'Le lien est peut-être périmé, ou la page a été retirée dans une version plus récente de cette documentation.',
    ],
    'sign_in' => [
        'title' => 'Connectez-vous pour continuer',
        'heading' => 'Cette page nécessite une connexion',
        'body' => 'Vous n’êtes pas connecté, ou votre connexion a expiré.',
        'action' => 'Se connecter',
    ],
    'forbidden' => [
        'title' => 'Accès refusé',
        'heading' => 'Vous n’avez pas accès à cette page',
        'body' => 'Vous êtes connecté, mais cette documentation ne vous a pas été partagée. Demandez l’accès à son propriétaire.',
    ],
    'unavailable' => [
        'title' => 'Temporairement indisponible',
        'heading' => 'La connexion est temporairement indisponible',
        'body' => 'Cette documentation est protégée par :provider, et ce fournisseur ne répond pas. Votre accès n’a pas changé ; le site ne peut pas le vérifier pour le moment et refuse donc plutôt que de deviner. Veuillez réessayer dans quelques minutes.',
    ],
    'chrome' => [
        'search' => 'Rechercher',
        'search_placeholder' => 'Rechercher dans la documentation',
        'search_results' => 'Résultats de recherche',
        'no_results' => 'Aucun résultat',
        'close' => 'Fermer',
        'versions' => 'Versions',
        'languages' => 'Langues',
        'downloads' => 'Téléchargements',
        'outdated' => 'Vous lisez une ancienne version de cette documentation.',
        'latest' => 'Lire la dernière version',
        'preview' => 'Ceci est une version de prévisualisation.',
        'sign_in' => 'Se connecter',
        'sign_out' => 'Se déconnecter',
    ],
];
