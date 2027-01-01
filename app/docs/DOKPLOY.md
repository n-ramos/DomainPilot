# Mise en ligne sur Dokploy

Procédure exécutée le 31/12/2026 sur Dokploy 0.32.2, sauf la sauvegarde, la restauration et le retour arrière, essayés seulement en local (voir [TESTS.md](TESTS.md)).

Prévois environ 3 Go de mémoire et 5 Go de disque libres. Aucun port n'est publié, Traefik n'est pas modifié et le socket Docker n'est pas monté.

## Installer

1. Mets le dépôt sur ton hébergeur Git. `.env` et `.env.*` en sont exclus.
2. Prépare les secrets sur ta machine, depuis `app/` :

    ```bash
    bin/installer.sh https://domaines.exemple.fr
    ```

    Le script crée `.env.production` et n'écrase jamais un fichier existant. **Copie `APP_KEY` dans ton gestionnaire de mots de passe** : sans elle, les jetons d'une sauvegarde sont illisibles.

3. Dans Dokploy, crée un service **Compose** relié au dépôt, avec le chemin `app/compose.production.yaml` (ou `compose.production.yaml` si `app/` est la racine du dépôt).
4. Colle le contenu de `.env.production` dans **Environment**.
5. Dans **Domains**, ajoute ton adresse : service `web`, port `8080`, HTTPS avec Let's Encrypt.
6. Déploie. `migrate` prépare la base et s'arrête ; `web`, `worker`, `scheduler`, `renderer`, `egress`, `postgres` et `redis` doivent être sains.
7. Crée ton compte depuis le terminal du conteneur `web` :

    ```bash
    php artisan domainpilot:user owner toi@exemple.fr --name="Ton nom"
    ```

8. Connecte-toi et active le second facteur.

L'adresse de DomainPilot ne doit pas dépendre d'un domaine que tu comptes migrer avec lui.

## Les services

| Service             | Rôle                                                    | Réseau                 |
| ------------------- | ------------------------------------------------------- | ---------------------- |
| `web`               | FrankenPHP, port 8080                                   | interne, sortie        |
| `worker`            | Horizon : opérations, surveillance, captures            | interne, sortie, rendu |
| `scheduler`         | tâches planifiées, un seul exemplaire                   | interne, sortie        |
| `renderer`          | Chromium, sans secret d'application ni base             | rendu seulement        |
| `egress`            | seul accès web de Chromium, refuse les adresses privées | rendu, sortie          |
| `postgres`, `redis` | données                                                 | interne seulement      |

Les dossiers temporaires des conteneurs applicatifs sont en mémoire et bornés : 64 Mo pour `/tmp` et `storage/framework`, 16 Mo pour `bootstrap/cache`. Une erreur « No space left on device » dans leurs journaux vient de là, pas du disque.

Les conteneurs applicatifs ont une racine en lecture seule, aucune capacité Linux et ne tournent pas en root. Les données durables sont dans les volumes `postgres`, `redis` et `stockage` : ne coche pas la suppression des volumes en supprimant le service.

## Plages réseau

Les réseaux utilisent des plages fixes (`10.213.150.0/26`), car Docker peut échouer avec « all predefined address pools have been fully subnetted » sur un hôte qui porte beaucoup de projets. Si cette plage est déjà prise, change-la à la fin de `compose.production.yaml`.

## Proxys de confiance

`TRUSTED_PROXIES` accepte par défaut tout réseau privé. Un autre conteneur du réseau de Traefik peut alors annoncer une fausse adresse de visiteur. Si tu connais le réseau de Traefik, indique-le seul, puis vérifie qu'une connexion affiche la bonne adresse dans **Paramètres › Sécurité**.

## Chromium et le noyau de l'hôte

Chromium garde son bac à sable grâce à `renderer/seccomp.json`. Sur certains hôtes, dont Ubuntu 23.10 et suivants, AppArmor peut restreindre les espaces de noms qu'il utilise. Si les captures échouent, lis les journaux de `renderer` : un message sur `sandbox` ou `zygote` pointe vers cette cause. N'ajoute pas `--no-sandbox` ; adapte le profil AppArmor de ce conteneur. Le reste de l'application fonctionne sans les captures.

## Mettre à jour

Chaque changement de version fusionné dans `main` publie, une fois la CI verte, les images sur GHCR et une release GitHub. Dokploy n'en dépend pas : il construit depuis la branche.

Augmente la version affichée dans la barre latérale à chaque mise en ligne : `npm version minor --no-git-tag-version` (ou `patch` pour une correction).

**Si tu viens de la 1.6.0** : le mot de passe seul est désormais refusé à un compte qui n'a qu'une clé d'accès. **Avant** la mise à jour, vérifie que ta clé fonctionne ou active un TOTP. Sinon, seul `domainpilot:user reset-mfa` rouvre l'accès. **Après**, ferme les autres sessions dans **Paramètres › Sécurité** : celles déjà ouvertes restent valides.

### Depuis DomainPilot

**Paramètres › Mise à jour** annonce la nouvelle version et l'installe : Dokploy sauvegarde la base, puis déploie la branche suivie. Si la sauvegarde échoue, rien n'est installé. La version est aussi cherchée deux fois par jour. Un bouton **Mettre à jour** apparaît alors dans la barre latérale et demande confirmation avant d'installer. Les propriétaires reçoivent aussi une notification par version, réglable dans **Paramètres › Profil**.

À prévoir une fois :

- une connexion au Dokploy qui héberge DomainPilot, synchronisée, avec une clé autorisée à déployer et à sauvegarder ce service. DomainPilot s'y reconnaît à son adresse ;
- une sauvegarde PostgreSQL de la base `domainpilot` dans l'onglet **Backups** du service ;
- un dépôt GitHub relié à Dokploy. S'il est privé, ajoute le jeton ci-dessous.

Le bouton installe ce que contient la branche à cet instant : ne fusionne que ce que la CI a validé. Il ne revient pas en arrière. Si tu déploies une copie du dépôt, c'est la version de ta copie qui compte : synchronise-la avec l'original pour recevoir les mises à jour.

#### Lire les versions d'un dépôt privé

**Dépôt public : laisse `DOMAINPILOT_UPDATE_TOKEN` vide.** Un jeton expiré bloquerait la lecture. Pour un dépôt privé :

1. Sur GitHub, ouvre **Settings › Developer settings › Personal access tokens › Fine-grained tokens**, puis **Generate new token**.
2. Choisis **Only select repositories** et ce seul dépôt, puis **Contents : Read-only**. Aucun autre droit.
3. Dans Dokploy, ajoute `DOMAINPILOT_UPDATE_TOKEN=` suivi du jeton dans **Environment**, puis redéploie.
4. Dans DomainPilot, clique sur **Vérifier** dans **Paramètres › Mise à jour**.

Sans jeton, la version reste inconnue et la barre latérale n'annonce rien. **Installer la dernière version**, dans la même page, fonctionne quand même.

### À la main

1. Sauvegarde et contrôle l'archive ([EXPLOITATION.md](EXPLOITATION.md)).
2. Pousse la nouvelle version et déploie. Les migrations passent avant le démarrage des autres services ; si elles échouent, ceux-ci ne démarrent pas.

## Revenir en arrière

**Sans changement de base** : redéploie le commit précédent.

**Avec un changement de base** : redéploie le commit précédent, puis restaure la sauvegarde faite avant la mise à jour. La restauration garde d'abord une copie de l'état présent.

Un retour arrière ne touche rien chez les fournisseurs. Pour une zone DNS, utilise **Zone DNS › Historique**.

## Essayer la pile en local

```bash
bin/installer.sh http://localhost:8099
```

Ajoute `SESSION_SECURE_COOKIE=false` dans `.env.production`, pour cet essai seulement, puis :

```bash
docker compose -p domainpilot-essai --env-file .env.production -f compose.production.yaml -f compose.local.yaml up -d --build --wait
```
