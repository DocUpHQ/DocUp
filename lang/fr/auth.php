<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

return [

    'login' => [
        'title' => 'Connexion',
        'subtitle' => 'Connectez-vous au portail de documentation',
        'email' => 'Adresse e-mail',
        'password' => 'Mot de passe',
        'submit' => 'Se connecter',
        'forgot' => 'Mot de passe oublié ?',
        'locale_label' => 'Langue',
    ],

    /*
    | §8.13.5 step-up re-authentication.
    */
    'confirm' => [
        'title' => 'Confirmez votre mot de passe',
        'intro' => 'Cette action est sensible : veuillez confirmer votre mot de passe pour continuer.',
        'password' => 'Mot de passe',
        'submit' => 'Confirmer',
    ],

    /*
    | §8.13.4 authentification à deux facteurs.
    */
    'two_factor' => [
        'title' => 'Authentification à deux facteurs',
        'intro' => "Saisissez le code de votre application d'authentification.",
        'code' => 'Code de vérification',
        'recovery_prompt' => 'Utiliser un code de récupération',
        'recovery_code' => 'Code de récupération',
        'submit' => 'Continuer',
    ],

    'forgot' => [
        'title' => 'Réinitialiser votre mot de passe',
        'intro' => 'Nous vous enverrons un lien pour choisir un nouveau mot de passe.',
        'email' => 'Adresse e-mail',
        'submit' => 'Envoyer le lien',
        'sent' => 'Si cette adresse correspond à un compte, un lien pour réinitialiser son mot de passe est en route.',
    ],

    'profile' => [
        'email_needs_step_up' => 'Confirmez à nouveau votre mot de passe avant de changer votre adresse e-mail.',
    ],

    'email_change' => [
        'subject' => 'Confirmez votre nouvelle adresse e-mail pour :installation',
        'line' => 'Une personne connectée à votre compte a demandé à utiliser cette adresse.',
        'action' => 'Confirmer cette adresse',
        'expires' => 'Le lien ne fonctionne qu\'une fois, pendant :minutes minutes, et seulement si vous êtes connecté. Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message : rien ne change.',
        'requested' => 'Consultez votre nouvelle adresse : votre adresse e-mail changera lorsque vous suivrez le lien envoyé.',
        'done' => 'Votre adresse e-mail a été modifiée.',
        'invalid' => 'Ce lien n\'est pas valide. Refaites la demande depuis votre profil.',
    ],

    'email_changed' => [
        'subject' => 'L\'adresse e-mail de votre compte :installation a changé',
        'line' => 'L\'adresse e-mail de votre compte est désormais :address.',
        'not_you' => 'Si vous n\'êtes pas à l\'origine de ce changement, contactez votre administrateur immédiatement : quiconque détient cette adresse peut réinitialiser votre mot de passe.',
    ],

    'reset' => [
        'title' => 'Choisir un nouveau mot de passe',
        'password' => 'Nouveau mot de passe',
        'confirm' => 'Confirmer le nouveau mot de passe',
        'submit' => 'Enregistrer',
    ],

    'failed' => 'Ces identifiants ne correspondent à aucun compte.',
    'throttle' => 'Trop de tentatives. Veuillez réessayer dans :seconds secondes.',

    /*
    | §8.12.16 — page d'identification du lecteur, pour le pilote `ldap`.
    |
    | 🛑 `failed` est UNE seule phrase pour toutes les causes : voir la note
    | de la version anglaise. Distinguer « mot de passe incorrect » de
    | « utilisateur inconnu » fournirait un oracle d'énumération sur
    | l'annuaire de l'exploitant.
    */
    'reader_password' => [
        'title' => 'Saisissez le mot de passe',
        'intro' => 'Cette documentation est protégée par un mot de passe.',
        'username' => 'Nom d’utilisateur',
        'password' => 'Mot de passe',
        'submit' => 'Continuer',
        'failed' => 'Ce mot de passe n’a pas fonctionné. Veuillez réessayer.',
    ],

    'reader_sign_in' => [
        'title' => 'Connectez-vous pour continuer',
        'intro' => 'Cette documentation est privée. Connectez-vous avec votre compte :directory.',
        'username' => 'Identifiant',
        'password' => 'Mot de passe',
        'submit' => 'Se connecter',
        'failed' => "Cet identifiant et ce mot de passe n'ont pas fonctionné. Veuillez réessayer.",
    ],
];
