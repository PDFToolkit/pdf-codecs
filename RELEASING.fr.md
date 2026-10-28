# Publier PDFToolkit image codecs

[English](RELEASING.md) | Français

Ce paquet optionnel possède ses propres versions, à partir de `0.1.0`. Avant
1.0, utiliser une nouvelle version mineure pour des fonctionnalités ou des
changements incompatibles d’API, et une version corrective pour des corrections
compatibles. Composer obtient la version depuis un tag annoté immuable
`vX.Y.Z` ; ne pas ajouter de champ `version` au manifeste.

## Préparer un candidat

1. Examiner les changements locaux et les versions distantes. Répartir
   implémentation, non-régression, validation indépendante et documentation de
   publication dans des commits atomiques cohérents.
2. Mettre à jour les deux changelogs, README, guides des codecs, provenances et
   licences. Décrire les mécanismes réellement pris en charge, les exclusions
   et les limites des oracles. Conserver l’indépendance vis-à-vis du cœur PDF,
   de Reader et des processus natifs.
3. Utiliser des dépendances stables et commiter le verrou de développement.
   Exécuter `composer validate --strict`, `composer install`,
   `composer check-platform-reqs`, `composer audit --locked` et `composer check`.
4. Exécuter tous les oracles indépendants applicables. Comparer exactement les
   coefficients ou échantillons lorsque le format le permet ; expliciter et
   justifier les tolérances d’arrondi ou d’interpolation. Conserver les rapports
   et l’identité des sources.
5. Pousser le candidat propre et exiger la réussite de tous les jobs Quality
   sous PHP 8.3, 8.4 et 8.5 pour son commit exact. Ne pas taguer un changement
   ultérieur non testé.
6. Préparer des notes bilingues indiquant version, compatibilité, périmètre
   validé, limites significatives et liens vers les guides pertinents.

## Publier et vérifier

Créer un tag annoté sur le SHA complet validé et le pousser sans forcer.
Publier une release GitHub avec les notes préparées. Ne jamais déplacer ni
remplacer un tag publié ; corriger une publication avec une nouvelle version.

Enregistrer le dépôt GitHub sur Packagist lors de la première publication.
Pour chaque version, vérifier que la version stable et les références
source/dist de Packagist identifient le commit du tag choisi. Installer la
version stable exacte dans un consommateur neuf via les dépôts Composer par
défaut, sans dépôt path ou VCS. Vérifier que la bibliothèque s’installe sans le
cœur ni Reader. Vérifier les contrôles déclenchés par le tag, en plus de ceux
du candidat initial.

L’intégration Reader et le site de documentation ont des publications
distinctes. Mettre à jour la suggestion du paquet optionnel et la dépendance
stable de développement de Reader après publication de ce paquet. Fixer dans
l’inventaire du site la version publiée et le SHA exact du tag, générer guides
et API depuis ce checkout indépendant, puis valider et publier le site.
Fournir les liens des versions, le résultat des installations stables et les
preuves de validation lorsque le travail est terminé.
