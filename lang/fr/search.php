<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Recherche : capacités du moteur, leurs notes et les illustrations
|--------------------------------------------------------------------------
|
| §9.5.2 : textes construits en PHP et affichés sur la page des réglages de
| recherche (RM-71).
|
*/

return [
    'capability' => [
        'implicit_and' => 'ET implicite entre les termes',
        'exact_phrase' => 'Expression exacte entre guillemets doubles',
        'scope_filters' => 'Filtres de portée (projet, collection, self)',
        'typo_tolerance' => 'Tolérance aux fautes de frappe',
        'prefix' => 'Recherche par préfixe',
        'proximity' => 'Classement par proximité',
        'stemming' => 'Racinisation',
        'field_weights' => 'Pondération par champ',
        'highlighting' => 'Surlignage des résultats',
    ],

    'note' => [
        'mysql_typo_tolerance' => 'Une faute de frappe ne renvoie rien. InnoDB compare des mots entiers à un index exact (§8.16.2).',
        'mysql_prefix' => 'La recherche par préfixe en mode booléen existe dans MySQL mais n’est pas proposée : ce serait un terme que DocUp accepte ici et ignore sur Meilisearch, ce qui rendrait fausse la « suite identique » de §8.16.12.',
        'mysql_proximity' => 'Les termes sont combinés par ET ; leur proximité n’influe pas sur le score. Une expression exacte permet de demander qu’ils soient adjacents.',
        'mysql_stemming' => 'Un mot ne correspond qu’à lui-même : `deploying` ne correspond pas à `deploy` (§8.16.2).',
        'meilisearch_stemming' => 'Pas de racinisation. Meilisearch tolère les fautes de frappe, ce qui couvre une bonne part des mêmes échecs, mais `deploying` ne correspond toujours pas à `deploy` — la même limite que le moteur par défaut, atteinte par un autre chemin.',
        'meilisearch_prefix' => 'Appliquée par le moteur au dernier mot d’une requête, comme Meilisearch le fait par défaut. Il n’existe pas d’OPÉRATEUR de préfixe, car §8.16.12 fixe une seule syntaxe pour tous les pilotes et le moteur par défaut n’en a pas.',
    ],

    'illustration' => [
        'results' => 'des résultats',
        'no_results' => 'aucun résultat',
        'matches_deploy' => 'correspond à deploy',
        'not_deploy' => 'ne correspond pas à deploy',
        'about_100k' => 'environ 100 000 résultats',
        'short_refused' => 'deux caractères, et le plus petit jeton indexé par ce serveur est de :min',
        'short_allowed' => 'le plus petit jeton indexé par ce serveur a été abaissé à :min, les termes de deux caractères correspondent donc',
        'stopword' => 'un mot vide ; ce serveur en compte :count',
        'stopword_table' => 'un mot vide de :table, la liste configurée de ce serveur, qui en compte :count',
        'no_stopwords' => 'ce moteur n’a pas de mots vides, un mot courant est donc cherché comme un autre',
        'typo_tolerated' => 'ce moteur tolère les fautes de frappe, une faute correspond donc quand même',
        'typo_refused' => 'une faute de frappe, et ce moteur ne tolère pas les fautes',
        'stems' => 'ce moteur racinise, les deux mots partagent donc une racine',
        'no_stem' => 'ce moteur ne racinise pas : un mot ne correspond qu’à lui-même',
        'common_term' => 'trois caractères franchissent le minimum, un terme courant correspond donc à la moitié du corpus (mesuré sur :sections sections, ADR 0004)',
    ],
];
