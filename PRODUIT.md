# Parcours et intégrations

## Inventaire et assistant

Vue grille avec miniatures et tableau avec miniature au survol ou focus, recherche, tri, filtres projet, registrar, serveur, statut. Préférences persistantes. Fiche par domaine avec résumé, routes, DNS, mail, sécurité, SEO, santé, aperçu et journal. Afficher expiration, renouvellement automatique, coût annuel et devise quand connus. Distinguer une valeur inconnue de zéro.

1. Connecter un domaine existant, réserver ou acheter. Import en lecture seule depuis les fournisseurs, dédoublonnage par FQDN normalisé avec IDNA. Vérifier la propriété. Gandi en priorité, Infomaniak selon capacités, autres registrars par délégation manuelle. Cloudflare pour le DNS et les protections, sans transfert du domaine. Comparer disponibilité, prix initial, taxes, renouvellement, confidentialité par extension et statut du titulaire. Ne pas promettre l’anonymat. En cas d’achat, proposer le devis avant confirmation et revalider immédiatement avant paiement. Commande désactivée par défaut.
2. Choisir un modèle modifiable et enregistrable. Réservation seule sans site, mail ou crawl. Vitrine avec HTTPS, WAF, monitoring, SEO, mail optionnel. SaaS avec Resend et Turnstile en option. API sans indexation ni CAPTCHA interactif par défaut. Staging privé sans Search Console ni capture par défaut.
3. Chaque hôte peut pointer vers une application ou un service Compose d’un serveur Dokploy différent, une destination externe ou aucune. Distinguer instance Dokploy, serveur cible, projet, environnement, application, port, chemin et certificat. Tester la connexion, importer les associations existantes. www facultatif avec redirection canonique explicite. Afficher les conflits avec les routes existantes. Prévisualiser les variables Laravel proposées, modifier seulement les clés choisies, demander confirmation avant redéploiement.
4. Activer les services indépendamment. Signaler les prérequis, autoriser une étape manuelle. Afficher la progression persistante et les tâches à effectuer, relancer uniquement les étapes incomplètes. Un domaine sans serveur doit pouvoir avoir du mail ou du DNS. Exemple de recette dans RECETTE.md.

## Zones DNS

Importer la zone du fournisseur faisant autorité avant migration. Demander un export si nécessaire, ne jamais considérer une découverte publique comme exhaustive. Rapprocher zone, routes, SPF, DKIM, DMARC, MX, CAA, TXT de validation, SRV et délégations. Sauvegarder la zone, signaler chaque conflit et préserver les entrées inconnues. Préparer Cloudflare et vérifier la fidélité avant changement NS. Traiter DNSSEC et les DS existants selon la procédure du registrar, contrôler la résolution et la propagation, rétablir la chaîne de confiance. Pas de bascule si inventaire incomplet ou DS incompatible.

CRUD A, AAAA, CNAME, MX, TXT, CAA, SRV, NS avec champs adaptés, priorité, poids, port, TTL, proxy et commentaires. Filtrer, importer/exporter JSON et BIND avec aperçu, historique des versions et restauration par diff. Valider noms relatifs et absolus, wildcard, racine, conflits CNAME selon fournisseur, SPF unique, TTL, cibles MX et valeurs SRV. Préserver les TXT multiples. Proposer une seule source de vérité pour DNS et routes, avec origine manuelle ou gérée et détection de dérive. L’éditeur autonome de la maquette simplifie cette synchronisation. Ne pas écraser une entrée manuelle lors d’un changement de serveur.

## Services

- Cloudflare. Proxy facultatif sur hôtes web compatibles, DNS seul pour le mail. HTTPS Full strict après validation du certificat d’origine, protections WAF et règles disponibles sur le plan gratuit. Préserver les webhooks, API et sessions privées. Ne pas activer HSTS global ni cache HTML privé par défaut. Turnstile par projet, clé publique et secret distincts, exemple Laravel qui valide Siteverify, hostname et action côté serveur. Afficher « intégration requise » jusqu’au contrôle applicatif.
- Resend. Appliquer RESEND.md pour l’envoi transactionnel et la validation DNS. La réception reste indépendante.
- Google. OAuth serveur, autorisations minimales, vérification DNS TXT via Site Verification, propriété de domaine Search Console, sitemap configurable après validation et statistiques avec période. Conserver les anciens jetons. Ne pas soumettre les sites privés. Gérer les délais et la révocation.
- Santé. Mesurer HTTP, latence, endpoint applicatif autorisé, DNS, TLS, expiration registrar, état des déploiements et authentification mail. DNSBL si conditions et accès le permettent. Statut inconnu si non vérifiable. Historique, incidents dédoublonnés, maintenance et retour à la normale. Notifications au choix par mail ou webhook. Sonde externe facultative sur Raspberry Pi, sans intervention sur le Pi pendant le développement.

## Documentation à consulter

- https://api.gandi.net/docs/domains/
- https://developer.infomaniak.com/
- https://developers.cloudflare.com/api/
- https://developers.cloudflare.com/turnstile/
- https://docs.dokploy.com/docs/api
- https://resend.com/docs/
- https://developers.google.com/site-verification/
- https://developers.google.com/webmaster-tools/
