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
        'sign_in_prompt' => 'Vous avez accès à cette documentation ?',
    ],
    'sign_in' => [
        'title' => 'Connectez-vous pour continuer',
        'heading' => 'Cette page nécessite une connexion',
        'body' => 'Vous n’êtes pas connecté, ou votre connexion a expiré.',
        'action' => 'Se connecter',
    ],
    // RM-505 : un lien de partage protégé par un mot de passe.
    'share_password' => [
        'title' => 'Mot de passe requis',
        'heading' => 'Ce lien demande un mot de passe',
        'body' => 'La personne qui vous a envoyé ce lien a le mot de passe. Vous le saisissez une seule fois dans ce navigateur.',
        'label' => 'Mot de passe',
        'action' => 'Continuer',
        'failed' => 'Ce mot de passe n’est pas le bon. Vérifiez-le auprès de la personne qui vous a envoyé le lien.',
    ],
    'share_password_accepted' => [
        'title' => 'Mot de passe accepté',
        'heading' => 'Mot de passe accepté',
        'body' => 'Ce navigateur peut désormais lire ce que couvre le lien.',
        'action' => 'Continuer',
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
        'administrators' => 'Pour les administrateurs : le tableau de bord, où la page Accès du projet montre l’état du fournisseur',
    ],
    'chrome' => [
        // Placeholders are `:name`; resources/js/chrome/docup.js fills them.
        'skip' => 'Aller à la page',
        'page_start' => 'Début de la page',
        'documentation' => 'Documentation',
        'search' => 'Rechercher',
        'search_label' => 'Rechercher dans cette documentation',
        'search_prompt' => 'Saisissez votre recherche.',
        'search_not_configured' => 'La recherche n’est pas configurée pour ce projet.',
        'search_unavailable' => 'La recherche est indisponible.',
        'search_busy' => 'La recherche est occupée. Réessayez dans un instant.',
        'search_one_result' => '1 résultat',
        'search_results' => ':count résultats',
        'version' => 'version',
        'feedback_question' => 'Cette page vous a-t-elle été utile ?',
        'feedback_yes' => 'Oui',
        'feedback_no' => 'Non',
        'feedback_thanks' => 'Merci.',
        'feedback_not_recorded' => 'Non enregistré : ce site n’a pas reçu de consentement pour mesurer.',
        'feedback_not_sent' => 'Non envoyé : votre navigateur a refusé l’envoi. Réessayer ?',
        'banner_old_version' => 'Vous lisez la version :version, qui n’est pas la version actuelle.',
        'banner_development_version' => 'Ceci est la version de développement (:version). Elle peut décrire un comportement non publié.',
        'banner_pull_request' => 'Ceci est une version de pull request. Ce n’est pas une documentation publiée.',
        'banner_page_untranslated' => 'Cette page n’est pas disponible en :requested.',
        'this_language' => 'cette langue',
        'action_old_version' => 'Aller à la version actuelle',
        'action_page_untranslated' => 'La lire dans une autre langue',
        'action_default' => 'Y aller',
        'version_page_absent' => 'page absente de cette version',
        'collection' => 'Projets',
        'api_viewer_unavailable' => 'La visionneuse de référence d’API n’est pas disponible. Le document ci-dessus décrit chaque opération.',
        'api_document_unavailable' => 'Le document d’API n’a pas pu être chargé.',
        'api_try_it_out' => '« Try it out » envoie les requêtes depuis votre navigateur vers :origins. Leur succès dépend des réglages CORS de cette API. Ce que vous saisissez reste dans cette page.',
    ],
];
