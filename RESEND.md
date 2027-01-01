# Resend · spécification prioritaire pour DomainPilot

## Deux usages distincts

1. Les notifications internes de DomainPilot partent par API avec un expéditeur préalablement vérifié, sélectionné explicitement dans les paramètres. Ne pas utiliser par défaut un domaine client. Prévoir un autre canal d’alerte pour une panne du service mail.
2. Chaque projet peut activer Resend pour son domaine exact ou un sous-domaine d’envoi. Un domaine sans serveur peut utiliser ce service. Désactivé par défaut même à l’import. Ne jamais connecter tout le portefeuille en masse. Sans activation, aucune création de domaine, clé ou entrée DNS. Le site et les boîtes existantes continuent de fonctionner indépendamment.

## Connexion et permissions

Prévoir RESEND_ADMIN_API_KEY dans les secrets serveur de DomainPilot uniquement, jamais dans le navigateur, une URL, le dépôt, un export, un log ou les applications clientes. La clé full_access fournie par le propriétaire permet de gérer les domaines. L’isoler dans le processus d’administration, ne pas s’en servir pour les envois ordinaires. Laisser ce champ vide dans .env.example. Ne demander aucune clé dans le chat. Si seule une clé sending_access est fournie, proposer le mode envoi seul avec expéditeur déjà vérifié, sans prétendre pouvoir lire les domaines.

Pour chaque projet, utiliser une clé sending_access restreinte au domaine vérifié. Confirmer le support de la restriction dans le schéma API et SDK installé avant toute création de clé. Si la restriction ne peut pas être garantie, guider la création dans le tableau de bord Resend et la saisie dans un champ secret. Ne jamais générer de clé plus large par défaut. Si création automatique, autorisation distincte, permission explicite, stockage chiffré immédiat du secret, identifiant distant, rotation et révocation confirmée. Ne jamais faire transiter la clé maître via Dokploy vers une app cliente.

## Parcours à implémenter

Dans Connexions, tester la connexion sans envoyer de message. Dans Messagerie, afficher domaine, application, statut réel, dernier contrôle, quota si disponible, action Vérifier, diagnostic DNS et test d’envoi. Dans l’assistant et la fiche domaine, choix sans envoi ou Resend, conservation des MX par défaut et choix de l’adresse From. Montrer la différence entre l’adresse From et un éventuel sous-domaine de retour. Éviter les doublons en sélectionnant un domaine déjà vérifié. Ne pas supposer que la validation d’un parent vaut pour chaque sous-domaine.

- Base HTTPS https://api.resend.com avec Authorization Bearer. Utiliser le SDK officiel ou le client HTTP Laravel. GET /domains paginé, normalisation IDNA, rapprochement par nom exact et équipe. Si absent et sélection explicite, après validation du plan POST /domains pour l’envoi uniquement. Pas de réception, tracking ou transfert de propriété implicite. Ne pas revendiquer un domaine d’une autre équipe. Conserver l’identifiant distant. En cas de timeout relire avant de recréer.
- GET /domains/{id} et lecture de records. Utiliser les types, cibles, noms, priorités et TTL réellement fournis pour l’envoi. Normaliser les noms relativement à la zone autoritative sans doubler le suffixe. Pas de sélecteur DKIM, SPF, région ni nom de retour codé en dur. Exclure les entrées de réception. Ne jamais modifier automatiquement les MX de réception à la racine, le SPF racine ou DMARC. Traiter les conflits du sous-domaine de retour, proposer une alternative compatible avec le fournisseur. Préserver les autres sélecteurs DKIM.
- Comparer à Cloudflare si la zone y est active et autorisée. Afficher un diff. Après approbation, créer uniquement les entrées nécessaires et manquantes en DNS seul. Sinon fournir la liste exacte à copier chez le DNS autoritaire. Aucun enregistrement de démonstration en production. En cas de changement concurrent, stopper et recalculer le diff.
- POST /domains/{id}/verify puis suivi asynchrone via GET /domains/{id}. Attendre le vrai résultat pour l’envoi. Afficher les erreurs par entrée, la prochaine tentative et une action de reprise. Limiter les tentatives avec délais progressifs et respecter Retry-After. Une requête de vérification acceptée ne prouve pas la validation. Ne jamais supprimer un domaine distant ou nettoyer ses DNS au simple retrait d’une association locale.
- Conserver les limites du plan configurables. Au moment du brief, Free affiche 3 domaines personnalisés, 100 emails/jour et 3 000/mois par équipe. Vérifier les conditions au déploiement. Sans API de consommation fiable, distinguer compteurs locaux et usage réel, lier à Usage chez Resend. Pas de surclassement, souscription ni suppression automatique pour libérer une place.
- Après validation, proposer une configuration Laravel compatible avec la version de l’application et ses dépendances. MAIL_MAILER=resend, RESEND_API_KEY limitée, MAIL_FROM_ADDRESS et MAIL_FROM_NAME. Vérifier le transport installé, proposer la dépendance manquante si nécessaire. Diff sans secrets, injection Dokploy et redéploiement sur accord uniquement. Les applications envoient directement via Resend, sans transiter par DomainPilot. Ne pas modifier une application externe sans autorisation.
- POST /emails pour un test explicitement demandé vers une adresse confirmée, From limité au domaine sélectionné. Idempotency-Key stable par opération, réconciliation des délais ambigus, jamais de rejeu aveugle au-delà de 24 h. Conserver l’identifiant, éviter de journaliser le contenu. Distinguer « accepté » de « livré ». En option, webhooks signés vérifiés sur corps brut avec secret séparé, protection contre rejeu et dédoublonnage des événements. Afficher rejets et plaintes, ne pas conclure à un placement en boîte principale.

## Recette complémentaire hors réseau

Tester clé absente, invalide ou envoi seul, domaine déjà vérifié en deuxième page, domaine non sélectionné, sous-domaine, conflit SPF, MX racine intact, DNS externe, quota complet, réponse 429, état en attente puis vérifié, double clic et timeout après création. Vérifier une seule création et un seul envoi, refus interprojets, contrôle du From, absence de secrets y compris dans les diffs, révocation sans suppression de zone, webhook invalide ou dupliqué. Aucun email réel pendant le développement.

## Sources officielles à revalider

- https://resend.com/docs/dashboard/api-keys/permissions
- https://resend.com/docs/api-reference/domains/create-domain
- https://resend.com/docs/api-reference/domains/verify-domain
- https://resend.com/docs/api-reference/api-keys/create-api-key
- https://resend.com/docs/api-reference/emails/send-email
- https://resend.com/docs/knowledge-base/account-quotas-and-limits
- https://resend.com/pricing
