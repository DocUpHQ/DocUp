<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

return [

    /*
    | RM-24 (O-03) : la page d'accueil après la connexion.
    */
    'home' => [
        'title' => 'Vos organisations',
        'intro' => 'Choisissez une organisation pour ouvrir ses projets.',
        'empty' => 'Vous n\'avez encore aucun rôle dans une organisation. Un administrateur de l\'une d\'elles peut vous inviter.',
        'open' => 'Ouvrir les projets',
        'sign_out' => 'Se déconnecter',
    ],

    /*
    | La page d'un projet (RM-71, §9.5.2).
    */
    'project' => [
        'nav_label' => 'Réglages du projet',
        'nav_access' => 'Accès',
        'nav_search' => 'Recherche',
        'nav_policy_simulator' => 'Simulateur de politique',
        'nav_analytics' => 'Statistiques',
        'nav_theme' => 'Thème',
        'nav_reader_chrome' => 'Habillage lecteur',
        'visibility' => 'Visibilité',
        'inherits_roles' => 'Hérite des rôles de l\'organisation',
        'yes' => 'oui',
        'no' => 'non',
        'builds' => 'Compilations',
        'no_builds' => 'Aucune compilation pour le moment.',
        'col_version' => 'Version',
        'col_state' => 'État',
        'col_queue' => 'File d\'attente',
        'col_started' => 'Démarrée',
        'queue_position' => 'position :position, :running en cours ; démarre dans :wait',
        'wait_unknown' => 'inconnu tant qu\'aucune compilation de cette version n\'est terminée',
        'wait_under_minute' => 'moins d\'une minute',
        'wait_one_minute' => 'environ une minute',
        'wait_minutes' => 'environ :minutes minutes',
        'composition' => 'Composition',
        'mount_version' => 'Version',
        'mounted_at' => 'Monté sur',
        'primary' => '/ (principal)',
        'source' => 'Source',
        'repository_root' => 'racine du dépôt',
        'min_access' => 'Accès minimal',
        'base_url_mode' => 'Mode d\'URL de base',
        'break_glass' => 'Accès en lecture d\'urgence',
        'break_glass_intro' => 'Permet de lire la documentation de ce projet pendant :minutes minutes, quelle que soit sa politique. Chaque propriétaire de l\'installation est alerté, et le motif est enregistré. Cela exige un second facteur et une connexion confirmée dans les cinq dernières minutes.',
        'break_glass_used' => ':used ouverture(s) sur :max utilisée(s) cette heure-ci.',
        'break_glass_open_by' => 'Ouvert par :who, jusqu’à :until : :reason',
        'you' => 'vous',
        'close' => 'Fermer',
        'reason' => 'Motif',
        'reason_help' => 'Au moins :min caractères, en toutes lettres : ce qui est cassé, et pourquoi lire ce projet est le moyen de le réparer.',
        'open_window' => 'Ouvrir une fenêtre d\'accès d\'urgence',
    ],

    /*
    | La liste des projets d'une organisation (RM-71, §9.5.2).
    */
    'projects' => [
        'empty' => 'Aucun projet pour le moment.',
    ],

    /*
    | Messages et erreurs de l'écran du thème (RM-19 D1-01).
    */
    'theme' => [
        'not_json' => 'Les jetons doivent être un objet JSON de noms de jetons et de valeurs.',
        'unreadable' => 'Le fichier envoyé n\'a pas pu être lu.',
        'published' => 'La révision :number est en ligne. Les lecteurs la reçoivent au prochain chargement de page.',
        'uploaded' => 'Enregistré sous :hash. Utilisez cette empreinte comme valeur d\'un jeton de ressource.',
    ],

    /*
    | L'écran des réglages de l'habillage lecteur (RM-55 D1-03, RM-111 A-12).
    */
    'reader_chrome' => [
        'saved' => 'Enregistré. Les lecteurs voient le changement au prochain chargement de page.',
    ],

];
