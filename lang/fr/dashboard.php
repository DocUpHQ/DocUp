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
    | Phase 43 (RM-19 D1-01) : messages et erreurs de l'écran du thème.
    */
    'theme' => [
        'not_json' => 'Les jetons doivent être un objet JSON de noms de jetons et de valeurs.',
        'unreadable' => 'Le fichier envoyé n\'a pas pu être lu.',
        'published' => 'La révision :number est en ligne. Les lecteurs la reçoivent au prochain chargement de page.',
        'uploaded' => 'Enregistré sous :hash. Utilisez cette empreinte comme valeur d\'un jeton de ressource.',
    ],

    /*
    | Phase 43 (RM-55 D1-03, RM-111 A-12) : l'écran des réglages de l'habillage lecteur.
    */
    'reader_chrome' => [
        'saved' => 'Enregistré. Les lecteurs voient le changement au prochain chargement de page.',
    ],

];
