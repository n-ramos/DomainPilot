# Installation et développement

## Prérequis

PHP 8.4 ou plus avec `pdo_pgsql`, `redis`, `intl` et `pcntl` ; Composer 2 ; Node 24 ; Docker avec Compose.

## Démarrer en local

Depuis `app/` :

```bash
docker compose up -d --wait
```

```bash
composer setup
```

```bash
composer dev
```

`composer setup` crée `.env`, la clé de chiffrement et la base, puis compile l'interface. `composer dev` lance ensemble le serveur, Horizon, le planificateur et Vite. L'application répond sur http://localhost:8000.

**Ce mode est réservé à ta machine.** `APP_ENV=local` affiche les erreurs détaillées et active des outils sans connexion : ne l'expose jamais sur Internet. Pour un serveur, suis [Installer avec les images publiées](#installer-avec-les-images-publiées).

PostgreSQL écoute sur 54350 et Redis sur 63790, en local uniquement.

## Installer avec les images publiées

Pour un serveur avec Docker Compose, sans Dokploy ni code source. Images `linux/amd64` seulement : sur ARM, construis-les depuis le dépôt.

1. Si les images sont privées, connecte Docker avec un jeton GitHub « classic » limité à `read:packages`. Sinon, passe à l'étape 2.

    ```bash
    docker login ghcr.io
    ```

2. Télécharge `domainpilot-compose.tar.gz` depuis la [dernière release](https://github.com/n-ramos/DomainPilot/releases/latest), extrais-le, puis dans le dossier `domainpilot` :

    ```bash
    DOMAINPILOT_REGISTRY=ghcr.io/n-ramos/ bin/installer.sh https://domaines.exemple.fr .env
    ```

    ```bash
    docker compose up -d --no-build --wait
    ```

    **Copie `APP_KEY`, dans `.env`, dans ton gestionnaire de mots de passe** : sans elle, les jetons d'une sauvegarde sont illisibles.

3. L'application répond sur `127.0.0.1:8099` (port modifiable par `DOMAINPILOT_PORT`). Place ton proxy HTTPS devant, avec l'en-tête `X-Forwarded-Proto`, puis crée le premier compte :

    ```bash
    docker compose exec web php artisan domainpilot:user owner toi@exemple.fr --name="Ton nom"
    ```

4. Connecte-toi et active le second facteur.

**Mettre à jour** : DomainPilot annonce chaque nouvelle version dans la barre latérale et dans **Paramètres › Mise à jour**, avec ces commandes. Dépôt privé : il faut un [jeton de lecture](DOKPLOY.md#lire-les-versions-dun-dépôt-privé).

```bash
bin/sauvegarde.sh creer
```

```bash
docker compose pull && docker compose up -d --no-build --wait
```

Le fichier `.env` suit `latest`. Pour fixer une version, change `DOMAINPILOT_VERSION`. À chaque version, compare `compose.production.yaml` avec celui de l'archive et remplace-le s'il a changé, sans toucher à `.env`.

**Revenir en arrière** : remets l'ancienne version dans `DOMAINPILOT_VERSION` et relance la seconde commande. Si la base avait changé, restaure ensuite la sauvegarde ([EXPLOITATION.md](EXPLOITATION.md)).

**Avec `docker run`** : possible, mais Compose est plus simple, car un seul conteneur ne suffit pas. Il faut PostgreSQL, Redis et trois conteneurs de l'image `domainpilot-app` avec les mêmes variables et le même volume `/app/storage/app/private` : la commande par défaut (port 8080), `php artisan horizon` et `php artisan schedule:work`. À chaque version, lance `php artisan migrate --force` avec la nouvelle image, puis recrée les trois. Les captures demandent en plus `domainpilot-renderer`. Variables et réglages exacts : `compose.production.yaml`.

L'application n'a jamais accès au socket Docker : hors de Dokploy, elle annonce la mise à jour mais ne peut pas l'installer elle-même.

## Données de démonstration

Elles ne servent qu'en développement. Dans `.env` :

```
DOMAINPILOT_DEMO=true
DOMAINPILOT_REQUIRE_MFA=false
```

```bash
php artisan migrate:fresh --seed
```

Attention : cette commande vide la base locale. Connexion : `demo@domainpilot.test`, mot de passe `demo-domainpilot`.

En démonstration, seuls les hôtes en `.test` sont simulés. Le mode est ignoré quand `APP_ENV=production` et les données ne sont pas créées.

## Premier propriétaire

L'inscription publique n'existe pas. Le premier compte se crée en ligne de commande, qui demande le mot de passe sans l'afficher :

```bash
php artisan domainpilot:user owner toi@exemple.fr --name="Ton nom"
```

À la première connexion, active un second facteur (application TOTP ou clé d'accès) : sans lui, les actions sensibles restent bloquées. Garde les codes de secours. Avec une clé d'accès seule, le mot de passe ne suffit plus à se connecter.

Autres actions de la même commande :

| Besoin                          | Commande                                                                     |
| ------------------------------- | ---------------------------------------------------------------------------- |
| Ajouter un membre à un projet   | `php artisan domainpilot:user member email --project="Projet" --role=viewer` |
| Changer un mot de passe perdu   | `php artisan domainpilot:user password email`                                |
| Retirer un second facteur perdu | `php artisan domainpilot:user reset-mfa email`                               |

`viewer` lit, `editor` modifie les domaines du projet. Les connexions, les achats et les réglages restent au propriétaire.

## Captures réelles en développement

Facultatif : la démonstration fournit ses propres images. Pour capturer de vrais sites, mets une valeur aléatoire dans `RENDERER_TOKEN`, puis :

```bash
docker compose --profile apercus up -d --build
```

## Vérifier le code

| Contrôle                  | Commande                     |
| ------------------------- | ---------------------------- |
| Style, types et tests PHP | `composer test`              |
| Types de l'interface      | `npm run types:check`        |
| Style de l'interface      | `npm run check`              |
| Parcours navigateur       | `npx playwright test`        |
| Service de rendu          | `npm --prefix renderer test` |

La base des tests PHP se crée une fois :

```bash
docker compose exec postgres createdb -U domainpilot domainpilot_test
```

Les tests PHP utilisent la base `domainpilot_test` et les parcours `domainpilot_e2e`, séparées de la base de développement. Les parcours ont besoin de `npx playwright install chromium` une première fois.

Toutes les variables sont commentées dans [.env.example](../.env.example).
