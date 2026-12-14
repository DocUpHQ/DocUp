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
    | Le simulateur de politique (RM-71, §9.5.2).
    */
    'policy_simulator' => [
        'title' => 'Simulateur de politique',
        'intro' => 'Pour une identité, sur une URL : ce que le lecteur obtiendrait, quelle règle l’a décidé, et quelle liaison l’a satisfait. Rien n’est servi et rien n’est enregistré au nom du lecteur ; la question posée est celle d’une vraie requête.',
        'host' => 'Hôte',
        'path' => 'Chemin',
        'identity' => 'Identité',
        'anonymous' => 'Anonyme (personne)',
        'reader' => 'Un lecteur de la documentation',
        'member' => 'Un membre du tableau de bord',
        'who' => 'Qui',
        'choose' => 'Choisir…',
        'address' => 'Depuis l’adresse (facultatif)',
        'surface' => 'Surface',
        'simulate' => 'Simuler',
        'refused_deprovisioned' => 'Cette identité a été déprovisionnée, il n’y a donc aucun lecteur à simuler.',
        'refused_unknown' => 'Aucune identité de ce type dans cette organisation.',
        'unresolved' => 'Cette URL ne correspond à rien à autoriser',
        'allowed' => 'Autorisé',
        'challenged' => 'Authentification demandée — :status',
        'denied' => 'Refusé — :status',
        'rule' => 'Règle',
        'rule_matched' => 'règle :position — :label (:effect)',
        'allow' => 'autoriser',
        'deny' => 'refuser',
        'no_rule' => 'aucune règle ne correspond ; décidé par le treillis de visibilité',
        'satisfied_by' => 'Satisfait par',
        'binding' => '— liaison « :binding »',
        'nothing' => 'rien',
        'reason' => 'Motif',
        'level' => 'Niveau',
        'level_detail' => 'requis :required, établi :established',
        'resolved_to' => 'Résolu vers',
        'policy_path' => 'Chemin vu par la politique',
        'mount_root' => '(racine du montage)',
        'routed_by' => 'Routé par',
        'identity_label' => 'Identité',
        'groups' => '— groupes : :groups',
        'groups_lapsed' => '(expirés : aucun annuaire ne les a confirmés récemment, ils ne comptent donc pas)',
        'publicly_cacheable' => 'Mise en cache publique',
        'yes' => 'oui',
        'no' => 'non',
        'redirects_to' => 'Redirige vers',
        'because' => 'Parce que',
        'unsimulatable_before' => 'Une règle correspondant à cette URL dépend de',
        'unsimulatable_after' => ', qu’aucune simulation ne peut établir : ces identifiants sont stockés sous forme d’empreinte, il n’y a donc rien à présenter. Un lecteur qui en détient un peut obtenir une autre réponse.',
        'shadow_rule' => 'La règle fantôme :position — :label aurait correspondu (:effect). Elle est enregistrée mais pas appliquée.',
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
        'title' => 'Thème',
        'intro_before' => 'L’image de marque de',
        'intro_after' => 'Un brouillon ne change rien de ce que voit un lecteur tant qu’il n’est pas publié, et l’aperçu ci-dessous est exactement l’image de marque que recevrait un lecteur de la version choisie.',
        'draft' => 'Préparer une révision',
        'tokens' => 'Jetons',
        'tokens_help' => 'Un objet JSON de noms de jetons et de valeurs. Les jetons de couleur acceptent une valeur ou une paire `{"light": …, "dark": …}`.',
        'preview_version' => 'Aperçu sur la version',
        'token_names' => 'Noms des jetons',
        'save_draft' => 'Enregistrer le brouillon et prévisualiser',
        'preview_title' => 'Aperçu de cette révision',
        'preview_on' => 'sur :version',
        'stylesheet' => 'Feuille de style :',
        'primary' => 'Principale',
        'resolved_tokens' => 'Jetons résolus',
        'col_token' => 'Jeton',
        'col_light' => 'Clair',
        'col_dark' => 'Sombre',
        'override_contrast' => 'Publier sous un contraste de 3:1.',
        'override_help' => 'La publication est refusée sous 3:1. Une dérogation exige un motif et reste auditée tant que la révision est en ligne.',
        'reason' => 'Motif',
        'publish' => 'Publier cette révision',
        'revisions' => 'Révisions',
        'no_revisions' => 'Aucune révision pour le moment. Le projet hérite du thème de son organisation.',
        'revisions_caption' => 'Révisions du thème, de la plus récente à la plus ancienne',
        'col_revision' => 'Révision',
        'col_state' => 'État',
        'col_contrast' => 'Contraste',
        'col_actions' => 'Actions',
        'overridden' => '(dérogation)',
        'preview' => 'Aperçu',
        'assets' => 'Ressources',
        'assets_intro' => 'Les fichiers envoyés sont analysés et réencodés, le SVG est assaini, et le nom d’origine du fichier est ignoré. L’empreinte enregistrée est la valeur que prend un jeton de ressource.',
        'kind' => 'Type',
        'label' => 'Libellé',
        'file' => 'Fichier',
        'upload' => 'Envoyer',
        'not_json' => 'Les jetons doivent être un objet JSON de noms de jetons et de valeurs.',
        'unreadable' => 'Le fichier envoyé n\'a pas pu être lu.',
        'published' => 'La révision :number est en ligne. Les lecteurs la reçoivent au prochain chargement de page.',
        'uploaded' => 'Enregistré sous :hash. Utilisez cette empreinte comme valeur d\'un jeton de ressource.',
    ],

    /*
    | L'écran des réglages de l'habillage lecteur (RM-55 D1-03, RM-111 A-12).
    */
    'reader_chrome' => [
        'title' => 'Habillage lecteur',
        'intro_before' => 'Ce que les lecteurs de',
        'intro_after' => 'voient autour de la documentation : l’habillage, ses bandeaux, la recherche et l’ordre de la liste des versions.',
        'chrome' => 'Habillage',
        'mode_injected' => 'Le sélecteur de version, la recherche et les bandeaux de DocUp sur chaque page.',
        'mode_api_only' => 'Rien n’est affiché ; votre thème lit les mêmes données depuis `/_/addons`.',
        'mode_off' => 'Ni habillage ni données. La recherche propre au générateur continue de fonctionner.',
        'banners' => 'Bandeaux',
        'notify_old' => 'Un lecteur sur une version plus ancienne que celle par défaut en est averti',
        'notify_development' => 'Un lecteur sur une version de développement en est averti',
        'notify_pull_request' => 'Un lecteur sur un aperçu de pull request en est averti',
        'search' => 'Recherche',
        'search_takeover' => 'Remplacer le champ de recherche du générateur par la recherche de DocUp',
        'search_selector' => 'Sélecteur du champ de recherche',
        'search_selector_help' => 'Uniquement des parties type, `#id`, `.classe` et `[attribut]`. Vide, il utilise la valeur par défaut, `input[type=\'search\'], [role=\'search\'] input`.',
        'version_order' => 'Ordre des versions',
        'version_order_intro' => 'Le même ordre détermine la liste des versions et quelle version est `stable`.',
        'order_by' => 'Trier par',
        'pin_channels' => 'Épingler `latest` et `stable` en haut de la liste',
        'move_up' => 'Monter :slug',
        'move_down' => 'Descendre :slug',
        'save' => 'Enregistrer',
        'saved' => 'Enregistré. Les lecteurs voient le changement au prochain chargement de page.',
    ],

];
