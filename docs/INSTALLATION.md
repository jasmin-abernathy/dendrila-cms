# Installer et utiliser Dendrila CMS

Cette version réunit le noyau, l’administration native, les médias et le forum dans une installation autonome. Elle ne modifie pas les sites existants et ne remplace pas leurs adaptateurs d’identité.

## Hébergement

- PHP 8.5 ou ultérieur et Composer 2 ; extensions PDO SQLite, mbstring, ctype, sodium, fileinfo et GD.
- SQLite est créé automatiquement dans `storage/site.sqlite`. Les procédures MariaDB ci-dessous concernent uniquement les installations historiques et les tests de compatibilité.
- HTTPS et une application d’authentification TOTP (6 chiffres, 30 secondes).
- Racine web strictement dirigée vers `public/`. `config/`, `storage/`, `vendor/` et le code serveur doivent rester hors de la racine publique.
- Le processus PHP doit pouvoir écrire dans `config/` et `storage/`, ainsi que dans son répertoire de sessions. Ces dossiers ne doivent pas être accessibles aux autres utilisateurs du serveur.

## Installation depuis le navigateur avec une racine publique imposée

1. Téléchargez `preparer-dendrila.html` dans les [versions publiées](https://github.com/jasmin-abernathy/dendrila-cms/releases) et ouvrez-le sur votre appareil. La page prépare un fichier `installer.php` et un code unique. Gardez ce code pour démarrer dans les 48 heures.
2. Déposez seulement `installer.php` à la racine publique d’un **domaine neuf** avec le gestionnaire de fichiers de l’hébergeur. Ouvrez `https://votre-domaine/installer.php` et saisissez le code.
3. Choisissez parmi les six thèmes. « Sobre et élégant » est présélectionné, et la photothèque est cochée à l’étape Modules. Confirmez la création automatique de la base SQLite privée.
4. Créez le compte propriétaire, vérifiez son deuxième facteur et ouvrez le back-office. Le dossier privé, le routage public et la configuration sont créés par l’assistant. Une fois l’installation terminée, les deux adresses d’installation renvoient un statut 410.

Ce parcours exige PHP 8.5, HTTPS et une racine publique sous `public_html` qui applique les règles Apache incluses. PHP doit pouvoir écrire à côté de `public_html`, y compris quand le domaine utilise un sous-dossier. Le lanceur s’arrête avant de copier les fichiers publics si le dossier privé ne peut pas être créé à cet endroit. La racine publique peut conserver `.well-known/` pour les certificats et un dossier `cgi-bin/` vide. Les autres fichiers déjà présents font refuser le démarrage. Pour reprendre après fermeture du navigateur, utilisez le code du même exemplaire. Gardez-le jusqu’à la fin de l’installation.

Le parcours ci-dessous reste disponible quand l’hébergement permet de pointer le domaine vers le sous-dossier `public/` du ZIP.

## Installation du ZIP sans SSH ni Composer sur l’hébergement

Un paquet prêt à extraire est généré par le workflow GitHub Actions **Build installable Dendrila ZIP**. L'archive `dendrila-cms-web-install.zip` contient les classes PHP, les six thèmes avec leurs médias et l'autoloader Composer de **production**. Aucune connexion Composer ni accès SSH n'est requis pour l'installation sur l'hébergement.

1. Téléchargez `dendrila-cms-web-install.zip` dans les [versions publiées](https://github.com/jasmin-abernathy/dendrila-cms/releases), puis extrayez l'archive dans un **dossier privé** accessible depuis le gestionnaire de fichiers (par exemple `/home/compte/apps/dendrila-cms/`), sans remplacer de site existant.
2. Dans la gestion de domaines de l'hébergeur, configurez le **DocumentRoot du domaine** vers le sous-dossier `dendrila-cms/public/` uniquement. **Ne placez jamais** `config/`, `src/`, `vendor/` ou `storage/` dans la racine publique. Si l'hébergeur ne permet pas cette configuration, arrêtez ici : il faut une autre méthode de déploiement, pas un contournement de protection.
3. Activez PHP 8.5+, HTTPS et les extensions requises. Ouvrez `https://votre-domaine/preflight.php` pour vérifier les prérequis et les permissions.
4. Assurez-vous que `pdo_sqlite` est actif. L’assistant crée la base privée automatiquement.
5. Ouvrez `https://votre-domaine/` : l'accueil redirige vers `/install.php`. À l'étape « Accès », un code de propriété aléatoire propre à votre session est affiché.
6. Dans le gestionnaire de fichiers, créez `dendrila-cms/config/ownership-proof.txt` **hors de la racine publique**, avec le code exactement indiqué sur la page. Cliquez sur « Vérifier le fichier et continuer ». Dendrila lit puis supprime ce fichier. Le contrôle refuse une mauvaise valeur, un fichier trop volumineux, une preuve réutilisée ou un site déjà installé.
7. Choisissez le thème et ses aperçus, les modules, saisissez les paramètres de la base et créez votre compte avec TOTP. La fin de l'installation verrouille le parcours, publie une page d'accueil et crée le menu.

**Important :** l'archive n'est pas un installateur qui peut être jeté dans `public_html/` sans configuration. Le découpage entre racine publique et fichiers privés est une condition de sécurité. La preuve de propriété exige un accès au gestionnaire de fichiers, mais **aucun terminal ni clé de préparation CLI**. Le code ne remplace pas automatiquement un site client existant et ne modifie pas le DNS.

La CI produit le ZIP avec `python3 bin/build-web-release.py` après `composer install --no-dev --optimize-autoloader`, puis l'extrait dans un dossier neuf et vérifie en HTTP local : diagnostic, première visite redirigée, preuve hors webroot, affichage du sélecteur des thèmes et absence d'exposition d'un fichier privé. Les tests de publication et de restauration MariaDB sont exécutés séparément.

## Installation neuve avec terminal (alternative)

Depuis la racine du dépôt :

```sh
composer install --no-dev --optimize-autoloader
php bin/prepare-install.php
```

Conserver la clé affichée, valable une heure, puis ouvrir `https://votre-domaine/install.php`.

1. Saisir la clé d’installation.
2. Choisir parmi les six thèmes, avec leurs aperçus du même contenu.
3. Cocher les modules utiles : médiathèque et/ou forum.
4. Indiquer l’accès à la base dédiée. L’écran explique les besoins du noyau et des modules choisis.
5. Donner un nom et une origine HTTPS au site, créer le compte propriétaire et enregistrer la clé TOTP dans une application d’authentification. Conserver aussi cette clé dans un gestionnaire de mots de passe.
6. Valider le code courant. Attendre le code suivant pour ouvrir `/admin/`.

La base reste obligatoire même sans module : pages, révisions, comptes, permissions et navigation sont relationnels. Les modules partagent cette base ; le schéma complet est installé mais les fonctionnalités optionnelles restent désactivées si elles ne sont pas cochées. Cette version ne propose pas de mode sans base.

Une page d’accueil publiée et un menu sont créés. La configuration privée est écrite dans `config/local.php` et l’installation est verrouillée. Les variables du serveur prévalent sur ce fichier : ne pas laisser d’anciennes variables DB_DSN/DB_USERNAME/DB_PASSWORD sur un nouvel hébergement.

En cas d’échec après création de tables, consulter les journaux et reprendre avec une nouvelle base vide. L’installateur n’efface jamais une base existante. Pour renouveler une clé expirée avant installation, relancer la commande de préparation.

## Routage web

Le serveur doit servir les fichiers existants et envoyer les autres URL vers `public/index.php`. Les répertoires `/admin/` et `/forum/` utilisent leur `index.php`. Exemple Nginx à adapter au socket PHP de l’hébergement :

```nginx
root /srv/dendrila/public;
index index.php;
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ \.php$ {
    try_files $uri =404;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param HTTPS on;
    fastcgi_pass unix:/run/php/php8.5-fpm.sock;
}
```

Le bloc doit être placé dans un serveur TLS. Si TLS est terminé par un proxy, configurer le serveur PHP pour reconnaître HTTPS à partir de ce proxy de confiance ; l’application ne fait pas confiance aveuglément à un en-tête transmis par le visiteur.

Pour un essai strictement local : `APP_ENV=local php -S 127.0.0.1:8080 -t public public/router.php`. Le mode local accepte HTTP uniquement depuis la boucle locale ; ne pas l’exposer publiquement.

## Éditer et publier

Dans `/admin/`, créer une page ou ouvrir une page existante. Modifier les textes, ajouter et ordonner les blocs, enregistrer chaque bloc, puis prévisualiser et publier. Un enregistrement ne publie pas : le site continue d’afficher la dernière version publiée. Compléter les champs obligatoires des blocs avant publication.

Les blocs comprennent texte, texte enrichi, image, galerie, bouton, intégration, cartes, questions/réponses, valeurs et statistiques. Les blocs inconnus déjà présents sont conservés. Pour les images, téléverser les fichiers dans la médiathèque puis sélectionner leur référence ; les fichiers privés sont servis via le point d’accès média.

Le menu permet d’ajouter une page existante. Les changements de menu sont visibles après leur enregistrement. Les permissions du compte sont vérifiées par le serveur à chaque action.

## Personnaliser l'apparence

Après connexion au compte propriétaire ou administrateur, ouvrir `/admin/appearance.php` depuis le tableau de bord. Choisir l’un des six thèmes livrés, activer seulement les couleurs de marque à remplacer, choisir éventuellement deux familles de police système et indiquer les URLs HTTPS du logo et du logotype. Les couleurs désactivées sont héritées du thème.

L'enregistrement est protégé par un jeton CSRF et un verrou de version ; les URL, couleurs et polices sont validées par les mêmes contrats que le moteur de thèmes. Un couple explicite texte/fond doit respecter un contraste minimum de 4,5:1. Les visiteurs et les aperçus utilisent les nouveaux réglages immédiatement, sans modifier les contenus publiés ni installer de fichiers distants. Les applications MMW voient la version de configuration augmenter. Les variables `DENDRILA_BRAND_JSON` de déploiement conservent leur priorité pour leurs clés.

Cette fonctionnalité s'applique au front natif Dendrila. Un site client conservant son HTML et sa CSS historiques (ex. Prestadmin) doit garder son adaptateur visuel dédié ; ne jamais lui appliquer automatiquement l'habillage générique.

## Comptes et forum

Le propriétaire peut générer un lien d’invitation depuis `/admin/accounts.php`. Choisir un rôle adapté ; le rôle membre permet de participer au forum sans éditer les pages. Partager le lien par son canal habituel : aucun e-mail n’est envoyé automatiquement. Le lien expire après 48 heures et ne sert qu’une fois. L’invité définit son mot de passe et son TOTP.

La désactivation d’un compte révoque ses sessions. Le propriétaire ne peut pas se désactiver lui-même par cette interface. Il n’existe pas encore de parcours public « mot de passe oublié » ni de codes de secours : conserver les identifiants et la clé TOTP en lieu sûr.

Si le forum est activé, `/forum/` affiche les discussions publiées. Les membres connectés soumettent leurs messages ; un modérateur les publie ou les rejette et peut verrouiller une discussion. L’interface de cette version gère le texte ; le service technique de photos du forum n’est pas encore exposé dans ce formulaire.

## Sauvegarder et mettre à jour

Sauvegarder ensemble `storage/` (dont SQLite pour les installations neuves) et `config/local.php`, ainsi que le dump MariaDB pour les sites historiques dans un emplacement privé. La clé d’authentification du fichier de configuration est nécessaire pour lire les secrets TOTP chiffrés. Tester une restauration sur un hébergement séparé avant la première mise en production.

Pour une mise à jour d’un site historique MariaDB : sauvegarder, suspendre les écritures, déployer la version de code retenue, exécuter Composer, lancer `php bin/migrate.php`. Le parcours de mise à jour SQLite devra être validé séparément ; ne pas relancer l’installateur. Le script charge la configuration privée du site ; les variables du serveur restent prioritaires. Vérifier le site public, la connexion et la publication avant réouverture. Ne jamais relancer l’installation sur une base existante.

Les contrats MMW v1 restent disponibles. L’association d’un client MMW et le remplacement des adaptateurs de sites historiques nécessitent une validation dédiée ; les sessions web natives ne créent pas automatiquement un appareil MMW.

## Vérification

`composer lint` et `composer test` exécutent les contrôles sans base. Les tests PDO exigent des bases de test dédiées ; ne jamais leur fournir une base de production. `tests/install-pdo-run.php` utilise `INSTALL_DB_NAME` et les accès DB. `tests/install-browser.cjs` crée une base SQLite privée et attend PHP, Playwright et le serveur local sur le port 8080. Le workflow Native privacy core prépare ces conditions sous PHP 8.5 / MariaDB 11.4.

## Périmètre de stockage de la V1

Le choix retenu pour les installations web neuves est SQLite, même pour une vitrine : les transactions, les révisions publiées, les permissions et les révocations reposent sur ce stockage. Le CMS utilise un adaptateur et des migrations SQLite pour les installations initiales. L’installateur explique la base et la crée automatiquement hors de la racine publique. Les tests de restauration et de concurrence approfondis propres à SQLite restent à compléter.

Les galeries ne sont proposées que si la médiathèque est raccordée. Dans une collection (cartes, FAQ, informations, chiffres), enregistrer les champs avant d’ajouter, déplacer ou retirer un élément. Le maximum est de 50 éléments par collection. Les types texte et rich_text conservent les retours à la ligne mais échappent le HTML : il ne s’agit pas d’un éditeur HTML libre. Les contenus externes acceptent les adresses d’intégration HTTPS YouTube sans cookies, Vimeo et OpenStreetMap et restent bloqués avant consentement.

## Restaurer sur un autre hébergement

1. Sur une copie isolée, déployer la même version du code et installer ses dépendances.
2. Pour un site SQLite, restaurer le fichier privé `storage/site.sqlite` sauvegardé lorsque les écritures sont suspendues. Pour un site historique MariaDB, créer une base dédiée vide et importer le dump SQL complet.
3. Restaurer ensemble `config/local.php` et `storage/`, hors du répertoire public. Restreindre `local.php` à son propriétaire (0600).
4. Adapter DB_DSN, DB_USERNAME, DB_PASSWORD, APP_BASE_URL, MEDIA_PRIVATE_ROOT, MEDIA_PUBLIC_ENDPOINT et FORUM_PRIVATE_ROOT aux nouveaux emplacements ; conserver DENDRILA_AUTH_KEY. Si des variables serveur existent, les adapter également.
5. Vérifier accueil, pages publiées, invisibilité des brouillons, images, TOTP et comptes désactivés avant toute bascule. Ne pas lancer l’assistant d’installation sur cette restauration.

La CI exécute un dump MariaDB et une archive des fichiers privés de test, les restaure dans une autre base et un autre répertoire, puis vérifie ces propriétés. Les archives privées de test ne sont pas publiées comme artifacts.

Les six thèmes exécutables et leurs ressources locales sont inclus dans le dépôt : aucun second checkout n’est nécessaire sur l’hébergement. Les aperçus d’installation et les pages publiques utilisent le même thème. Voir `docs/DESIGN-STYLES.md` pour les correspondances, l’identité de marque et la mise à jour versionnée des thèmes.

## Centre de mises à jour (paquets gérés à partir de la version 0.1.0-alpha.2)

Le menu **Mises à jour** est réservé aux administrateurs. Il affiche la version du paquet,
recherche les publications officielles GitHub une fois par jour et permet de choisir le
canal stable ou de test. L’installation automatique est désactivée initialement.
Les préversions restent toujours manuelles. Les modes automatiques couvrent les
correctifs de sécurité identifiés explicitement par la ligne `Dendrila-Update-Type: security` dans les notes officielles, les correctifs, les versions mineures ou toutes les versions stables. Un administrateur
peut lancer la recherche et l'installation à tout moment. Aucune adresse de site,
identité, clé ni information de contenu n'est transmise à GitHub.

La mise à jour nécessite PHP ZIP, SQLite privée standard, un paquet officiel contenant
`release.json`, et les droits d'écriture sur les fichiers distribués. Les archives sont
téléchargées uniquement depuis GitHub par HTTPS et vérifiées avec l'empreinte SHA-256
du fichier publiée par l'API GitHub ; le manifeste contrôle aussi chaque fichier.
Cette vérification repose sur la confiance envers le dépôt GitHub et TLS, pas sur une
signature indépendante. Les fichiers personnalisés ou non gérés ne sont jamais
écrasés silencieusement. La mise à jour ne remplace ni `config/local.php`, ni les
médias, ni les paramètres privés. Une copie SQLite cohérente et les fichiers affectés
sont sauvegardés dans `storage/updates/`. Une migration invalide déclenche la restauration.
Les sauvegardes doivent être surveillées et archivées hors de l'hébergement.

Le contrôle est lancé lors d'une visite administrateur. Pour assurer l'automatisation
même sans visite, configurer dans le panneau d'hébergement une tâche quotidienne :
`php /chemin/prive/dendrila-cms/bin/update.php cron`. Pour une installation avec le
lanceur et une racine web séparée, ajouter le chemin absolu de la racine publique
comme dernier argument. En cas d'interruption brutale, le verrou de maintenance
bloque les requêtes ; depuis le gestionnaire SSH exécuter `php bin/update.php recover`
(avec la racine publique si séparée) avant réouverture. Ne jamais supprimer le marqueur
de maintenance à la main.

**Installations antérieures et clones Git :** ils ne comportent pas le manifeste
de distribution initial. Une mise à niveau administrée et vérifiée est indispensable
avant de pouvoir activer le centre de mises à jour. Ne pas réinstaller, ni extraire
un paquet de force sur un site en production. Les sites historiques MariaDB restent
hors du périmètre de ce mécanisme.

Le fichier `VERSION` pilote les publications automatiques après fusion ; une version déjà publiée n’est jamais remplacée.
