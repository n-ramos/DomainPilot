# État de DomainPilot

Au 02/01/2027. Application dans `app/`. La maquette d'origine reste hors du dépôt public.

## Terminé

- Vue d'ensemble, projets, domaines, assistant de création, suivi et reprise des opérations.
- Registrars Gandi, Infomaniak, Scaleway, Hostinger et externe ; achat coupé par défaut.
- Domaines existants : retrouvés chez les registrars, Cloudflare, Dokploy et Coolify, reliés entre eux, puis resynchronisés chaque heure si l'option est active. Lecture seule chez les fournisseurs.
- Protection Cloudflare affichée par domaine et par site, d'après le proxy et non la seule présence de la zone.
- Notifications : cloche, centre, et envoi natif sur iPhone, Android et ordinateur (Web Push chiffré).
- Zones DNS : édition, import et export, historique, retour arrière, conflits, dérive.
- Cloudflare, Turnstile, plusieurs serveurs Dokploy et Coolify, Resend, Search Console.
- Stockage S3 : buckets, création privée, parcours et téléchargement. Ni suppression ni envoi.
- Sites d'un domaine : tous les sous-domaines sur la fiche, avec ceux qui sont en ligne mais pas encore suivis.
- Mise à jour depuis l'application, par le Dokploy qui l'héberge, après sauvegarde. Images et release publiées sur GitHub à chaque version, pour une installation Docker Compose.
- Surveillance, incidents, alertes, aperçus et comparaison, interface pour sonde externe.
- Comptes sans inscription, second facteur, clés d'accès, membres par projet, journal sans secret.
- Compose de développement et de production, sauvegarde et restauration, documentation.
- Connecteurs découpés : un dossier par fournisseur, un registre, un contrat commun. Recette dans [app/docs/CONTRIBUER.md](app/docs/CONTRIBUER.md).
- Audit qualité, sécurité, tests, interface et architecture, puis corrections : [app/docs/AUDIT-2026-12-31.md](app/docs/AUDIT-2026-12-31.md). Livré dans la version 1.7.0.
- Audit des jetons et des accès avant ouverture du code : [app/docs/AUDIT-2027-01-01.md](app/docs/AUDIT-2027-01-01.md).
- Version 1.10.0, en ligne depuis le 02/01/2027 : bouton de mise à jour dans le menu avec confirmation, retour en haut de page, alertes placées avant les domaines quand il y en a (écart voulu avec la maquette), corrections des six relectures (qualité, sécurité, interface, tests, connecteurs, documentation).
- Version 1.11.0 : notification aux propriétaires quand une nouvelle version est disponible.

## Preuves

Résultats de la dernière exécution complète dans le document lié. Pile de production démarrée, redémarrée, sauvegardée et restaurée en local. Détail, limites et captures : [app/docs/TESTS.md](app/docs/TESTS.md).

## Production

Une instance tourne sur Dokploy 0.32 depuis le 31/12/2026, avec Let's Encrypt et une sauvegarde nocturne vers un stockage S3. Une sauvegarde a été restaurée dans une base locale, jetons déchiffrés avec `APP_KEY`. Non essayés : la restauration par l'interface Dokploy et les captures Chromium sur ce serveur.

## Reste à faire avec toi

| Étape | Accès nécessaire |
|---|---|
| Vérifier chaque connecteur en lecture | jeton limité par fournisseur |
| Première écriture DNS réelle | un domaine sans enjeu |
| Premier envoi | clé Resend et webhook |
| Search Console | identifiant OAuth Google |
| Premier achat | compte prépayé et accord sur le devis |
| Sonde externe | programme à écrire et seconde machine |

## Limites

- Un achat resté incertain, ou refusé par le registrar après l'envoi, n'a pas d'issue dans l'interface : la fiche s'archive seulement.
- Avant une commande Gandi, DomainPilot lit l'état de création. La réponse de Gandi pour un nom jamais commandé n'est pas documentée : si ce n'est pas une 404, l'achat s'arrête avant l'envoi. À vérifier avant le premier achat.
- La CI construit et démarre les images puis les publie, mais ne déploie pas : la mise en ligne reste manuelle. Images `linux/amd64` seulement.
- Hors de Dokploy, DomainPilot annonce une nouvelle version et donne les commandes, sans pouvoir l'installer : le socket Docker n'est jamais monté.
- Notifications natives : inscription et envoi testés face à un service push simulé. Réception sur un vrai iPhone à confirmer avec le bouton Tester.
- Synchronisation automatique : une route supprimée dans Dokploy reste affichée dans DomainPilot jusqu'à son retrait à la main. Un seul chemin suivi par sous-domaine, la racine en priorité.
- Un domaine déduit de Dokploy est coupé à deux niveaux, trois pour les suffixes courants comme `.co.uk` ou `.asso.fr`.
- Scaleway ne signale pas les noms premium et n'accepte pas de prix maximum : le prix est relu juste avant l'achat.
- Coolify n'applique une route qu'au déploiement suivant.
- Stockage S3 : une adresse privée ou un port autre que 443 est refusé.
- Cloudflare, Infomaniak, Gandi et Dokploy ont été essayés par l'auteur avec un vrai compte, sans relevé fonction par fonction ni achat attesté. Les autres connecteurs n'ont pas d'essai réel consigné : leurs formats viennent des documentations officielles.
- Infomaniak ne communique pas le prix de renouvellement et n'accepte pas de DS externe par API.
- Le renouvellement payant se fait chez le registrar. Certaines extensions demandent des données que l'assistant ne collecte pas.
- La surveillance native ne voit pas la panne de son propre serveur.
- Un espace de travail par compte. 50 versions conservées par zone.
- Chromium peut demander un réglage AppArmor sur l'hôte.

## Décisions

- FrankenPHP classique plutôt qu'Octane : pas d'état partagé entre requêtes, charge faible.
- Actualisation périodique plutôt que WebSocket : un service de moins.
- Récupération de compte en ligne de commande : l'accès ne dépend d'aucun domaine ni mail géré.
- Chromium isolé derrière un proxy de sortie, seul chemin vers le web.
- Servir une image n'enregistre pas la session, pour ne pas écraser une requête concurrente.

## Dépôt

GitHub : `n-ramos/DomainPilot`, branche `main`. Licence AGPL-3.0.
