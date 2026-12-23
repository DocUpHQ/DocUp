<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
| La page du compte de la personne (RM-318, §17 P48).
*/
return [
    'title' => 'Votre compte',
    'intro' => 'Vos informations, votre mot de passe et votre façon de vous connecter.',
    'profile' => 'Profil',
    'name' => 'Nom',
    'email' => 'Adresse e-mail',
    'password' => 'Mot de passe',
    'password_intro' => 'Changer votre mot de passe vous déconnecte partout ailleurs.',
    'current_password' => 'Mot de passe actuel',
    'new_password' => 'Nouveau mot de passe',
    'password_help' => 'Au moins 10 caractères, avec une majuscule, une minuscule, un chiffre et un symbole.',
    'confirm_password' => 'Confirmez le nouveau mot de passe',
    'save_password' => 'Changer le mot de passe',
    'password_updated' => 'Votre mot de passe a été changé. Vos autres sessions ont été fermées.',
    'two_factor' => 'Connexion en deux étapes',
    'two_factor_on' => 'Activée. Vous confirmez chaque connexion avec un code de votre application d\'authentification.',
    'two_factor_off' => 'Désactivée. Activez-la pour qu\'un mot de passe volé ne suffise pas à se connecter à votre place.',
    'two_factor_manage' => 'Gérer la connexion en deux étapes',
    'two_factor_enable' => 'Activer la connexion en deux étapes',
    'agents' => 'Applications d’IA connectées',
    'agents_intro' => 'Les applications que vous avez autorisées à lire la documentation en votre nom. Ce que chacune lit est envoyé à son propre service.',
    'agents_none' => 'Vous n’en avez connecté aucune.',
    'agents_application' => 'Application',
    'agents_organisation' => 'Organisation',
    'agents_granted' => 'Connectée',
    'agents_used' => 'Dernière utilisation',
    'agents_never' => 'Jamais',
    'agents_actions' => 'Actions',
    'agents_disconnect' => 'Déconnecter',
    'agents_disconnect_named' => 'Déconnecter :name',
    'agents_disconnect_question' => 'Déconnecter :name ? Elle cesse de lire à sa prochaine requête.',
    'agents_disconnected' => 'Déconnectée.',
    'cancel' => 'Annuler',
];
