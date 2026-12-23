<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

return [

    'invitation' => [
        'title' => 'Accepter votre invitation',
        'summary' => 'Vous avez été invité à rejoindre :organisation en tant que :role, à l’adresse :email.',
        'signed_in_as' => 'Vous êtes connecté en tant que :email.',
        'accept' => 'Accepter l’invitation',
        'sign_in_first' => 'Cette adresse a déjà un compte. Connectez-vous, et vous reviendrez ici pour accepter.',
        'sign_in' => 'Se connecter pour accepter',
        'name' => 'Votre nom',
        'password' => 'Choisissez un mot de passe',
        'password_help' => 'Au moins 10 caractères, avec une majuscule, une minuscule, un chiffre et un symbole.',
        'password_confirmation' => 'Saisissez-le à nouveau',
        'create_and_accept' => 'Créer mon compte et accepter',
    ],

    'login' => [
        'title' => 'Connexion',
        'subtitle' => 'Connectez-vous au portail de documentation',
        'email' => 'Adresse e-mail',
        'password' => 'Mot de passe',
        'submit' => 'Se connecter',
        'forgot' => 'Mot de passe oublié ?',
        'locale_label' => 'Langue',
        // RM-330, RM-344 : pourquoi la dernière session a pris fin.
        'signed_out' => [
            'choice' => 'Vous êtes déconnecté.',
            'idle_title' => 'Vous avez été déconnecté',
            'idle' => 'Rien ne s’est passé pendant :minutes minutes, vous avez donc été déconnecté pour protéger votre compte. Reconnectez-vous pour continuer.',
            'absolute' => 'Les sessions prennent fin :hours heures après la connexion, vous avez donc été déconnecté. Reconnectez-vous pour continuer.',
            'ended' => 'Votre session avait déjà pris fin. Reconnectez-vous pour continuer.',
            'close' => 'OK',
            'dismiss' => 'Fermer',
        ],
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

    'two_factor_enrol' => [
        'title' => "Configurer l'authentification à deux facteurs",
        'required_because' => 'Votre compte détient un rôle qui l’exige :',
        'an_administrative_role' => 'un rôle d’administration',
        'required_installation' => "L'authentification à deux facteurs est obligatoire sur toute cette installation.",
        'required_organisation' => 'Elle est exigée par une organisation dont vous êtes membre.',
        'blocked_until_done' => 'Vous ne pourrez pas utiliser le tableau de bord tant que ce n’est pas terminé.',
        'optional' => "L'authentification à deux facteurs n'est pas obligatoire pour votre compte. La configurer quand même est une bonne idée.",
        'already_enrolled' => "L'authentification à deux facteurs est déjà configurée sur ce compte.",
        'start' => 'Commencer',
        'scan' => "Scannez ce code avec une application d'authentification, puis saisissez le code à six chiffres qu'elle affiche.",
        'manual_key' => 'Impossible de le scanner ? Saisissez cette clé à la main :',
        'code' => 'Code de votre application',
        'confirm' => 'Confirmer',
        'enabled' => "L'authentification à deux facteurs est activée.",
        'save_codes' => "Conservez ces codes de récupération en lieu sûr. Chacun ne fonctionne qu'une fois, et ils ne sont affichés qu'ici.",
        'continue' => 'Continuer vers le tableau de bord',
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
        'invalid' => 'Ce lien n\'est pas valide ou a expiré : votre adresse e-mail n\'a pas changé.',
    ],

    'email_changed' => [
        'subject' => 'L\'adresse e-mail de votre compte :installation a changé',
        'line' => 'L\'adresse e-mail de votre compte est désormais :address.',
        'not_you' => 'Si vous n\'êtes pas à l\'origine de ce changement, contactez votre administrateur immédiatement : quiconque détient cette adresse peut réinitialiser votre mot de passe.',
    ],

    'unsubscribe' => [
        'title' => 'Se désabonner',
        'intro_all' => 'Ne plus envoyer aucun e-mail de notification de cette installation à cette adresse.',
        'intro_one' => 'Ne plus envoyer d\'e-mail concernant :event de cette installation à cette adresse.',
        'submit' => 'Se désabonner',
        'done_all' => 'Vous ne recevrez plus d\'e-mail de notification de cette installation.',
        'done_one' => 'Vous ne recevrez plus d\'e-mail concernant :event de cette installation.',
    ],

    'reset' => [
        'title' => 'Choisir un nouveau mot de passe',
        'password' => 'Nouveau mot de passe',
        'password_help' => 'Au moins 10 caractères, avec une majuscule, une minuscule, un chiffre et un symbole.',
        'confirm' => 'Confirmer le nouveau mot de passe',
        'submit' => 'Enregistrer',
        'ask_again' => 'Demander un nouveau lien',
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

    'agent_sign_in' => [
        'title' => 'Connectez-vous pour relier un agent IA',
        'intro' => ':client souhaite lire la documentation de :organisation pour vous. Connectez-vous pour qu’il ne lise que ce que vous pouvez lire.',
        'docup' => 'Se connecter avec votre compte DocUp',
        'oidc' => 'Se connecter avec :name',
        'saml' => 'Se connecter avec :name',
        'password' => 'Saisir le mot de passe de :name',
        'next' => 'Votre accord vous sera demandé avant tout partage.',
    ],

    'agent_consent' => [
        'title' => 'Autoriser cette application d’IA ?',
        'intro' => ':client souhaite lire la documentation de :organisation pour vous.',
        'client' => 'Application',
        'host' => 'Son adresse',
        'registered' => 'Enregistrée par votre organisation',
        'redirect' => 'Votre réponse est envoyée à',
        'redirect_device' => 'Une application sur cet appareil (:host)',
        'organisation' => 'Organisation',
        'reads' => 'Ce qu’elle peut faire',
        'reads_value' => 'Rechercher et lire la documentation que vous pouvez lire. Elle ne peut rien modifier.',
        'lasts' => 'Pendant combien de temps',
        'days' => 'Jusqu’à :count jours, ou jusqu’à ce que vous la déconnectiez',
        'hours' => 'Jusqu’à :count heures, ou jusqu’à ce que vous la déconnectiez',
        'sent_title' => 'Ce qu’elle lit quitte DocUp',
        'sent' => 'Tout ce qu’elle lit est envoyé au service qui exploite :client. Ne l’autorisez que si vous faites confiance à :host pour de la documentation privée.',
        'sent_registered' => 'Tout ce qu’elle lit est envoyé au service qui exploite :client. Ne l’autorisez que si vous faites confiance à ce service pour de la documentation privée.',
        'allow' => 'Autoriser',
        'refuse' => 'Ne pas autoriser',
    ],

    'agent_approval' => [
        'title' => 'En attente d’approbation',
        'intro' => 'Un administrateur de :organisation doit approuver :client avant que vous puissiez la connecter. La demande lui a été envoyée.',
        'again' => 'Vérifier à nouveau',
        'later' => 'Une fois l’application approuvée, rechargez cette page. Si elle a expiré, reconnectez-vous depuis l’application.',
        'refused_title' => 'Cette application n’est pas autorisée',
        'refused_intro' => 'Un administrateur de :organisation a décidé que :client ne peut pas lire sa documentation.',
        'refused_later' => 'Contactez-le si vous pensez qu’il s’agit d’une erreur. Vous pouvez fermer cette page.',
        'address' => 'Son adresse est :host.',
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
