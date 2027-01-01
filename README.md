# DomainPilot

[![CI](https://img.shields.io/badge/CI-GitHub_Actions-047857?logo=githubactions&logoColor=white)](https://github.com/n-ramos/DomainPilot/actions/workflows/ci.yml)
[![Couverture PHP](https://img.shields.io/badge/couverture_PHP-99%2C6_%25-047857)](app/docs/TESTS.md#couverture)
[![PHPStan](https://img.shields.io/badge/PHPStan-0_erreur-047857)](app/phpstan.neon)
[![PHP](https://img.shields.io/badge/PHP-8.5-475569?logo=php&logoColor=white)](app/Dockerfile)
[![Laravel](https://img.shields.io/badge/Laravel-13-475569?logo=laravel&logoColor=white)](app/composer.json)
[![Vue](https://img.shields.io/badge/Vue-3-475569?logo=vuedotjs&logoColor=white)](app/package.json)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-18-475569?logo=postgresql&logoColor=white)](app/compose.production.yaml)

Domaines, DNS, serveurs Dokploy et Coolify, stockage S3, envoi de mails, protection, Search Console et surveillance dans une seule interface auto-hébergée, en français. Réserver un domaine seul y est aussi simple que mettre en ligne un SaaS complet.

![Vue d'ensemble de DomainPilot avec des données de démonstration](app/docs/captures/dash-1440.jpg)

Données de démonstration. [Toutes les captures](app/docs/TESTS.md#captures)

## Ce que ça fait

- **Domaines** : import, réservation, échéances et coûts. L'achat est coupé par défaut.
- **Sites** : chaque sous-domaine en ligne apparaît sur la fiche de son domaine et se surveille en un clic.
- **DNS** : éditeur de zone, import et export JSON ou BIND, historique, retour arrière et détection de dérive.
- **Serveurs** : chaque adresse pointe vers une application ou un service Compose, sur le serveur Dokploy ou Coolify de ton choix.
- **Stockage** : buckets S3, contenu et téléchargement. Rien n'y est supprimé.
- **Mails** : domaine d'envoi Resend, avec SPF et DKIM, sans toucher à ta réception.
- **Protection** : HTTPS, WAF, DNSSEC et Turnstile par Cloudflare.
- **Suivi** : disponibilité, certificats, incidents, alertes, captures des sites et Search Console.
- **Mise à jour** : un bouton sauvegarde la base puis redéploie DomainPilot par Dokploy. Ailleurs, l'application annonce la nouvelle version et donne les commandes.

**Rien n'est écrit chez un fournisseur sans un plan affiché puis approuvé.** Chaque étape est journalisée, et un achat incertain n'est jamais rejoué.

| Fournisseur | Rôle | Essai réel |
| --- | --- | --- |
| Gandi, Infomaniak | registrar et DNS | essayé, sans achat attesté |
| Scaleway, Hostinger | registrar et DNS | simulé |
| Cloudflare | DNS et protection | essayé |
| Dokploy | applications et routes | essayé |
| Coolify | applications et routes | simulé |
| Stockage S3 | buckets et fichiers | simulé |
| Resend | envoi de mails | simulé |
| Google | Search Console | simulé |

« Essayé » : utilisé par l'auteur avec son propre compte, sans que chaque fonction ait été vérifiée une par une. « Simulé » : développé d'après la documentation officielle et testé face à un double, sans essai consigné avec un vrai compte. Commence par une connexion en lecture.

Droits nécessaires et limites de chacun : [CONNECTEURS.md](app/docs/CONNECTEURS.md). Pour en ajouter un par PR : [CONTRIBUER.md](app/docs/CONTRIBUER.md).

## Démarrer en local

Il faut PHP 8.4 ou plus, Composer 2, Node 24 et Docker. Le code est dans `app/` :

```bash
cd app
```

```bash
docker compose up -d --wait
```

```bash
composer setup
```

```bash
composer dev
```

L'application répond sur http://localhost:8000. Extensions PHP, données de démonstration et premier compte : [INSTALLATION.md](app/docs/INSTALLATION.md).

Pour la production : [mise en ligne sur Dokploy](app/docs/DOKPLOY.md) ou [images publiées avec Docker Compose](app/docs/INSTALLATION.md#installer-avec-les-images-publiées).

## Qualité

Mesures du 02/01/2027, version 1.10.0. La [CI](.github/workflows/ci.yml) rejoue tous ces contrôles à chaque PR et à chaque changement de `main` ; elle échoue si la couverture PHP passe sous 98 %. Le badge de couverture est mis à jour à la main.

| Contrôle                         | Résultat                                       |
| -------------------------------- | ---------------------------------------------- |
| Tests PHP (Pest)                 | 789 réussis, 4 490 assertions                  |
| Couverture PHP                   | 99,6 % des instructions (4 885 sur 4 906)      |
| Parcours navigateur (Playwright) | 46 réussis, dont accessibilité WCAG 2.2 A et AA |
| Service de capture               | 4 réussis                                      |

La couverture ne compte que les tests PHP, pas l'interface Vue. Détail et limites : [TESTS.md](app/docs/TESTS.md).

## Performances

Images de production en local, sur un Mac M3 Pro. Temps médian de réponse du serveur, une requête à la fois :

| Page           | 9 domaines | 500 domaines |
| -------------- | ---------: | -----------: |
| Vue d'ensemble |      44 ms |        71 ms |
| Domaines       |      37 ms |        45 ms |
| Fiche domaine  |      33 ms |        33 ms |
| Zones DNS      |      21 ms |        47 ms |
| Monitoring     |      29 ms |        44 ms |

Le serveur web occupe 110 à 140 Mo de mémoire. Méthode, charge simultanée et comparaison avec la 1.7.0 : [BENCHMARK.md](app/docs/BENCHMARK.md).

## Sécurité

Pas d'inscription publique, second facteur obligatoire en production, jetons chiffrés en base et masqués dans les journaux. Chromium tourne isolé, sans accès à la base. Le socket Docker n'est jamais monté. [Audit des jetons et des accès](app/docs/AUDIT-2027-01-01.md), après l'[audit général](app/docs/AUDIT-2026-12-31.md). Une faille à signaler ? [SECURITY.md](SECURITY.md), jamais dans un ticket public.

## Documentation

- [Installation et développement](app/docs/INSTALLATION.md)
- [Mise en ligne, mise à jour, retour arrière](app/docs/DOKPLOY.md)
- [Sauvegarde, restauration, dépannage](app/docs/EXPLOITATION.md)
- [Contribuer](app/docs/CONTRIBUER.md)
- [État du projet et limites connues](ETAT.md)
- Cahier des charges : [parcours](PRODUIT.md), [mails](RESEND.md), [aperçus](APERCUS.md), [recette](RECETTE.md)

## Licence

[AGPL-3.0](LICENSE). Tu peux utiliser, modifier et redistribuer DomainPilot. Si tu proposes une version modifiée à d'autres personnes, même seulement en ligne, tu dois leur donner son code source : indique ton dépôt dans `DOMAINPILOT_REPOSITORY`, le lien « Code source » de l'application suivra.

Projet personnel, fourni sans garantie. Les réponses dépendent de mes disponibilités.
