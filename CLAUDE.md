# Mission

Construis un produit personnel auto-hébergé pour un développeur freelance qui gère plusieurs projets, domaines, registrars et serveurs Dokploy. Interface française. L’utilisateur veut réserver un domaine seul aussi facilement que mettre en ligne un SaaS complet. Aucun abonnement supplémentaire requis.

## Conduite du développement

- Inspecter d'abord le dépôt et préserver l'existant. Conserver cette maquette intacte dans le dossier de référence. Initialiser l'application dans app/ si le dossier est vide de code métier. Versionner les dépendances verrouillées. Ne jamais embarquer les données ou noms fictifs en production.
- Utiliser Laravel 13 si compatible, Vue 3, TypeScript, Inertia, shadcn-vue, Tailwind, Lucide, PostgreSQL, Redis, Horizon et scheduler. Docker Compose pour développement et déploiement Dokploy. Processus web, queues, scheduler singleton et rendu Chromium isolé. Ne pas remplacer Traefik. Stockage persistant privé. Sauvegardes et procédure de restauration testable.
- Ouvrir la maquette en navigateur, explorer les commandes, reproduire la hiérarchie, les espacements, Inter, ardoise et vert émeraude, clair/sombre. Pas de violet ni emoji. Remplacer les simulations par de vrais composants accessibles. Responsive 390, 768, 1440 px, clavier, focus, contrastes, composants français. Éviter les tableaux illisibles sur mobile. Prévoir chargement, erreur, vide, en attente, déconnecté et reprise.
- Commencer par une tranche fonctionnelle de bout en bout avec domaine importé, zone, route et aperçu. Ensuite assistant, connecteurs, monitoring, SEO et finition. Continuer jusqu’aux tests. Ne pas se limiter à un plan. Tenir un fichier ETAT.md avec preuves des tests et limites. Pas de nouvelle couche de services sans besoin.
- Valider les opérations disponibles dans les documentations officielles et la version connectée. Pour chaque connecteur annoncer ses capacités effectives, droits, offre et restrictions par extension. Isoler les adaptateurs de démo des adaptateurs réels. Aucun faux succès si l’API manque. Utiliser des fixtures locales pour les tests. Préparer les requêtes réelles sans les exécuter contre la production.
- Fournir .env.example sans secrets, scripts de démarrage, migrations, données de démo opt-in, tests, manuel premier administrateur, OAuth, permissions minimales par connecteur et guide Dokploy avec rollback. Tester build, types, migrations, redémarrage, navigateur et API. Signaler précisément tout test non exécuté.

## Garde-fous

Inscription publique désactivée. Premier propriétaire via CLI, MFA, réauthentification des opérations sensibles. Autorisation serveur par espace et projet pour chaque action, image et export. Chiffrer jetons, secrets et refresh tokens au repos, masquer dans les logs, isoler les clés de lecture et commande. Si .env.dokploy existe, le garder local, ignoré par Git, consommé uniquement côté serveur. Aucun secret en clair dans les captures, le prompt, les tâches sérialisées ou les diffs. Pas de montage du socket Docker. Ne pas faire dépendre la connexion de l’administrateur du bon fonctionnement d’un domaine géré.

Pour chaque action externe prévoir un plan lisible, validation des dépendances, approbation explicite liée à la version et au prix, journal avant/après masqué. Job unique par opération, verrou par domaine, reprises avec temporisation et réconciliation après timeout. Ne jamais rejouer un achat incertain. Recharger l’état distant avant écriture et bloquer si dérive. Respecter les quotas. Après erreur conserver les étapes réussies. Seules les actions réversibles peuvent être compensées, sur validation. Ne jamais annuler un achat ou effacer une ressource existante automatiquement.

Lire RESEND.md avant toute implémentation mail. Resend est l’unique connecteur d’envoi de cette version. Activer uniquement les domaines sélectionnés. Aucune installation SMTP à prévoir.
