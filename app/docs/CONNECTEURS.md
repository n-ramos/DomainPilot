# Connecteurs, permissions et limites

Chaque service est facultatif. Les connexions s'ajoutent dans **Connexions**. Le jeton est chiffré en base et ne réapparaît jamais dans l'interface. Le bouton de test lit les droits réels ; une capacité absente est affichée avec sa raison.

À la modification, un jeton laissé vide garde sa valeur ; un autre champ vidé est effacé. Retirer une connexion efface son jeton. Si tu la recrées, ses domaines, zones et routes s'y rattachent à la lecture suivante.

Pour ajouter un fournisseur : [CONTRIBUER.md](CONTRIBUER.md).

Limite commune : les requêtes suivent les documentations officielles consultées le 31/12/2026 et sont testées avec des réponses simulées. Cloudflare, Infomaniak, Gandi et Dokploy ont aussi été essayés par l'auteur avec un vrai compte, sans relevé fonction par fonction ; **les autres n'ont pas d'essai réel consigné**. Commence par une connexion en lecture et un domaine sans enjeu.

## Dokploy

- **Où** : Dokploy, _Settings_, _Profile_, _API/CLI_. Une connexion par serveur, adresse en `https://`.
- **Droits** : lecture des projets et services ; création, modification et suppression de domaines ; déploiement ; modification des variables si tu l'approuves.
- **Fait** : inventaire, association d'un domaine à une application ou à un service Compose, déplacement, détachement, redéploiement, variables.
- **Route déjà présente** : si ses réglages viennent de Dokploy ou y ont changé depuis la dernière lecture, ton accord est demandé avant de les remplacer.
- **Nouvelle adresse** : changer l'adresse d'une connexion redemande la clé, pour ne pas l'envoyer à un autre serveur.
- **Ne fait pas** : supprimer une application, toucher à Traefik ou redémarrer Docker. L'inventaire est relu chaque heure : synchronise le serveur avant de déplacer une route, sinon l'ancienne peut rester en place sans avertissement.
- **Webhook** : la connexion affiche une adresse à coller dans une notification « Custom ». Un déploiement réussi actualise l'aperçu.
- Documentation : https://docs.dokploy.com/docs/api

## Coolify

- **Où** : active l'API dans _Settings_, puis crée le jeton dans _Keys & Tokens_, _API Tokens_. Une connexion par installation, adresse en `https://`. Si tu limites l'API à certaines adresses IP, ajoute celle du serveur de DomainPilot.
- **Équipe** : un jeton ne voit que les ressources de son équipe. Donne-lui accès à toutes, sinon l'inventaire est partiel.
- **Nom déjà pris** : Coolify refuse le même nom sur deux applications, donc le plan se bloque. Détache d'abord la première route.
- **Autres domaines** : Coolify garde les noms d'une application dans une seule liste. Elle est relue juste avant l'écriture, seul le nom visé change, puis le résultat est contrôlé.
- **Après une route** : ajoutée ou retirée, elle ne prend effet qu'au déploiement suivant. DomainPilot ne redéploie pas de lui-même.
- **Webhook** : l'adresse donnée dans **Connexions** se colle dans _Notifications_, _Webhook_, avec l'événement de déploiement réussi.
- Documentation : https://coolify.io/docs/api/authorization

| Permission       | Sert à                                                                                                                                                        |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `read`           | Serveurs, applications, routes et déploiements. Suffit pour consulter.                                                                                        |
| `write`          | Ajouter ou retirer une route, écrire des variables.                                                                                                           |
| `deploy`         | Redéployer.                                                                                                                                                   |
| `read:sensitive` | Comparer les variables, et modifier les routes d'une application construite depuis un fichier Compose. Son propriétaire doit être administrateur de l'équipe. |

Ce que l'API ne permet pas :

- **Certificat par route** : en HTTPS, Coolify utilise celui du serveur ou de l'application. Le choix « personnalisé » est bloqué.
- **Nom générique** (`*.exemple.fr`) : refusé par Coolify.
- **Port d'une application** : on peut l'écrire, mais les versions récentes ne le relisent pas. Il s'affiche « non communiqué », et remplacer une telle route demande toujours ton accord.
- **Étiquettes gérées à la main** : l'écriture est refusée, elle n'aurait aucun effet.
- **Service Compose** : le redéploiement part, mais l'API n'en donne ni l'historique ni le résultat.
- **Variable verrouillée** : sa valeur n'est jamais lisible. Elle reste intacte tant que tu ne la choisis pas.

## Cloudflare

Crée un jeton d'API limité à tes zones (_My Profile_, _API Tokens_), jamais la clé globale.

| Permission                   | Utilité               |
| ---------------------------- | --------------------- |
| Zone › Zone › Edit           | créer une zone        |
| Zone › DNS › Edit            | entrées et DNSSEC     |
| Zone › Zone Settings › Edit  | HTTPS, HSTS, cache    |
| Zone › WAF › Edit            | règles personnalisées |
| Zone › Bot Management › Edit | anti-bot              |
| Zone › Cache Purge           | vider le cache        |
| Zone › Analytics › Read      | statistiques          |
| Compte › Turnstile › Edit    | widgets               |

Tu peux n'en donner qu'une partie : le reste s'affiche comme indisponible. DomainPilot ne change jamais d'offre Cloudflare. Les entrées de messagerie ne passent jamais par le proxy.

**Turnstile** : créer le widget ne protège rien à lui seul. L'état reste « Intégration requise » tant que l'application ne contrôle pas le jeton côté serveur. L'onglet Protection fournit le code Laravel (`siteverify`) et le code du formulaire.

Documentation : https://developers.cloudflare.com/api/

## Zones DNS, règles communes

- **Rien n'est remplacé sans accord** : une entrée lue chez le fournisseur ou saisie à la main n'est modifiée qu'après ton approbation du diff exact.
- **Racine** : un nom d'hôte (CNAME) à la racine est refusé si d'autres entrées y existent, car il effacerait MX et SPF. Indique une adresse IP.
- **Migration** : la zone du registrar n'est copiée que si ses serveurs de noms sont en service. Sinon, importe un export et confirme qu'il est complet.
- **TTL** : l'aperçu montre la valeur réellement publiée. « Automatique » devient 300 secondes chez Gandi et 3600 chez Infomaniak et Scaleway ; une valeur hors des bornes du fournisseur y est ramenée. Gandi et Infomaniak ne gardent pas les commentaires. Chez Gandi, les valeurs de même nom et de même type partagent un TTL : « Automatique » reprend celui des voisines, une autre valeur les change aussi et l'aperçu les montre.
- **Écriture interrompue** : ce qui est passé est relu et noté dans le journal.

## Gandi

- **Où** : un jeton d'accès personnel, limité à ton organisation, avec la gestion des domaines et, si besoin, LiveDNS.
- **Fait** : liste, disponibilité et prix, commande, serveurs de noms, DNSSEC, LiveDNS.
- **Commande** : renseigne le titulaire dans la connexion. Gandi débite le compte prépayé. Un contrôle à blanc précède toujours la commande.
- **À faire chez Gandi** : le renouvellement payant.
- Documentation : https://api.gandi.net/docs/domains/ et https://api.gandi.net/docs/livedns/

## Infomaniak

- **Où** : un jeton d'API avec le périmètre des domaines, et `dns` pour les zones.
- **Fait** : liste, disponibilité, commande (compte prépayé), serveurs de noms, zones.
- **Prix** : hors taxes, sans tarif de renouvellement. L'écran le dit au lieu d'inventer un montant.
- **À faire dans le Manager** : ajouter un DS externe, donc activer DNSSEC avec Cloudflare, et renouveler.
- Documentation : https://developer.infomaniak.com/docs/api

## Hostinger

- **Où** : hPanel, page API de ton profil (https://hpanel.hostinger.com/profile/api).
- **Droits** : Hostinger ne permet pas de limiter un jeton, il a tous les droits du compte. Donne-lui une date d'expiration et réserve-le à DomainPilot.
- **Fait** : liste, disponibilité et prix, commande, serveurs de noms (deux à quatre), zones.
- **Prix** : hors taxes, avec le renouvellement. Le prix d'un nom premium, ou d'une extension que le catalogue présente avec plusieurs tarifs d'un an, n'est pas communiqué : DomainPilot ne le commande pas.
- **Commande** : débite le moyen de paiement par défaut et utilise le profil WHOIS par défaut de l'extension. Les deux sont contrôlés avant l'envoi. L'API n'accepte ni prix maximal ni choix de confidentialité : règle la confidentialité dans hPanel.
- **Domaine payé mais pas enregistré** : l'étape s'arrête et te demande de terminer dans hPanel. Rien n'est commandé une seconde fois.
- **Zones** : les valeurs de même nom et de même type partagent un TTL ; « Automatique » devient 14400 secondes. Les commentaires ne sont pas gardés. Une entrée désactivée n'est pas lue, et Hostinger refuse de modifier ses voisines. Les entrées ALIAS ne sont pas lues : une migration s'arrête et les liste, pour que tu les recrées à la main. Ajouter un MX, un SPF ou un DKIM retire les entrées anti-usurpation que Hostinger place sur un domaine sans messagerie.
- **Reconnaissance** : seuls les serveurs de noms en `dns-parking.com` sont reconnus comme ceux de Hostinger.
- **Changement de serveurs de noms** : l'API ne lit pas les DS. DomainPilot vérifie que la zone en service ne publie aucune clé DNSSEC, et bloque sinon.
- **À faire dans hPanel** : ajouter un DS externe, donc activer DNSSEC avec Cloudflare, et renouveler.
- **Quota** : 90 requêtes par minute. La liste ne donne pas les serveurs de noms, ils sont lus au contrôle de chaque domaine.
- Documentation : https://developers.hostinger.com

## Scaleway

- **Où** : console Scaleway, _IAM_, _API keys_. Crée une application IAM dédiée et colle sa **clé secrète**, pas sa clé d'accès. L'identifiant du projet est dans ses réglages.
- **Droits** : `DomainsDNSFullAccess`, limité au projet. `DomainsDNSReadOnly` suffit pour lire ; l'écriture est alors refusée par Scaleway.
- **Fait** : liste, disponibilité et prix, commande, serveurs de noms, ajout d'un DS, zones et entrées.
- **Prix** : hors taxes, d'après la page de tarifs de Scaleway. L'API ne signale pas les noms premium : vérifie un nom court ou très recherché dans la console. Une extension vendue pour deux ans au moins (`.ai`) n'a pas de prix ici et se commande chez Scaleway.
- **Commande** : renseigne le titulaire dans la connexion. Scaleway débite aussitôt le moyen de paiement du compte. La compatibilité du titulaire est contrôlée avant l'envoi. L'API n'accepte pas de prix maximum : le prix est relu juste avant. Une société qui commande un `.fr` doit passer par la console, car il faut son SIREN.
- **À faire chez Scaleway** : activer le renouvellement automatique, coupé après une commande, et désactiver DNSSEC.
- **Zones** : chaque entrée est modifiée par son identifiant, les autres ne sont pas touchées. Les entrées dynamiques (géographie, poids, vue, état du service) s'affichent avec leur valeur par défaut et ne se modifient que chez Scaleway ; une migration s'arrête et les liste avant de ne copier que cette valeur. Les entrées ALIAS, non lues, sont listées de la même façon. Une sous-zone est une zone à part.
- **Domaines externes** : un domaine ajouté à Scaleway mais acheté ailleurs n'est pas listé comme domaine du compte ; sa zone reste utilisable.
- Documentation : https://www.scaleway.com/en/developers/api/domains-and-dns/

## Autre registrar

Choisis un registrar externe : tu saisis l'échéance et le coût, DomainPilot surveille le domaine et te donne les valeurs à recopier.

## Acheter un domaine

1. Mets `DOMAINPILOT_PURCHASES_ENABLED=true` et redéploie.
2. L'assistant affiche le nom exact, le prix et le renouvellement ; tu approuves ce devis précis. L'accord vaut 15 minutes. Passé ce délai, ou si le prix ou le renouvellement change, un nouveau devis est à approuver.
3. Une réponse perdue est vérifiée chez le registrar. Une commande incertaine n'est jamais relancée automatiquement, et sa fiche ne peut pas être retirée, seulement archivée.

Certaines extensions demandent des informations en plus (`.eu`, `.it`, `.es`…). Si l'API les refuse, commande chez le registrar puis importe le domaine.

## Resend

- **Clé d'administration** : une clé _Full access_ dans `RESEND_ADMIN_API_KEY`, côté serveur uniquement. Elle n'est jamais donnée à une application.
- **Clé d'application** : DomainPilot crée une clé `sending_access` limitée au domaine choisi.
- **Webhook** : dans Resend, crée un webhook vers `https://<ton-domaine>/api/webhooks/resend` avec les événements `email.*` et `domain.updated`, puis copie le secret dans `RESEND_WEBHOOK_SECRET`. Sans lui, la livraison n'est pas suivie.
- **Réception** : les MX existants ne sont jamais modifiés. Resend utilise le sous-domaine `send`.
- **Quotas** : l'API ne donne pas le nom de l'offre, mais DomainPilot reconnaît un compte gratuit (3 domaines, 100 mails par jour, 3 000 par mois) et ne bride pas un compte payant. `RESEND_LIMIT_*` permet d'imposer tes propres limites. Un envoi au-delà est refusé, sans changement d'offre.
- Documentation : https://resend.com/docs/

## Google Search Console

1. Dans Google Cloud, crée un projet et active _Google Search Console API_ et _Site Verification API_.
2. Configure l'écran de consentement. En mode _Testing_, ajoute ton adresse comme utilisateur de test ; Google y limite la durée des autorisations, passe en _Production_ pour un usage durable. Google demande alors une page d'accueil (`https://<ton-domaine>`) et des règles de confidentialité (`https://<ton-domaine>/confidentialite`).
3. Crée un identifiant OAuth _Application Web_ avec l'URI de redirection exacte `https://<ton-domaine>/google/retour`.
4. Renseigne `GOOGLE_CLIENT_ID` et `GOOGLE_CLIENT_SECRET`, redéploie, puis utilise **Connexions › Google Search Console**.

Portées demandées : `openid`, `email`, `siteverification` et `webmasters`. Une autorisation révoquée s'affiche comme telle.

## Stockage S3

- **Services visés** : AWS, Scaleway Object Storage, Cloudflare R2, OVHcloud, MinIO, et tout service compatible S3 qui accepte la signature V4 et l'adressage par chemin.
- **Fait** : liste des buckets, création d'un bucket privé, parcours par dossier, taille et date, téléchargement.
- **Ne fait pas** : supprimer un bucket ou un fichier, envoyer un fichier, ouvrir un accès public. La sauvegarde de la base reste dans Dokploy.

| Service       | Point d'accès                                  | Région             |
| ------------- | ---------------------------------------------- | ------------------ |
| AWS           | `https://s3.eu-west-3.amazonaws.com`           | `eu-west-3`        |
| Scaleway      | `https://s3.fr-par.scw.cloud`                  | `fr-par`           |
| Cloudflare R2 | `https://<compte>.r2.cloudflarestorage.com`    | `auto`             |
| MinIO         | ton adresse publique en HTTPS, sur le port 443 | vide, sauf réglage |

Le point d'accès ne contient jamais le nom du bucket. Une connexion couvre une région : pour une autre région AWS ou une juridiction R2, ajoute une connexion. Un serveur sur un réseau privé ou sur un port comme 9000 est refusé, comme toute adresse non publique.

**Droits minimaux**

- **Lecture, AWS** : `s3:ListAllMyBuckets`, `s3:ListBucket` et `s3:GetObject`. Ajoute `s3:CreateBucket` pour créer.
- **Scaleway** : `ObjectStorageReadOnly`, plus `ObjectStorageBucketsWrite` pour créer. La clé voit les buckets de son projet préféré.
- **Cloudflare R2** : _Admin Read only_ pour lire tous les buckets, _Admin Read & Write_ pour créer. _Object Read only_ est limité à des buckets choisis : remplis alors le champ **Bucket**.
- **Clé limitée à un bucket** : le champ **Bucket** évite la liste complète. La création est alors désactivée.

Exemple AWS, en lecture sur un seul bucket :

```json
{
    "Version": "2012-10-17",
    "Statement": [
        {
            "Effect": "Allow",
            "Action": "s3:ListBucket",
            "Resource": "arn:aws:s3:::mon-bucket"
        },
        {
            "Effect": "Allow",
            "Action": "s3:GetObject",
            "Resource": "arn:aws:s3:::mon-bucket/*"
        }
    ]
}
```

- **Création** : aucune ACL n'est envoyée, le bucket garde le réglage privé par défaut du fournisseur. Une réponse perdue n'est jamais rejouée : la liste est relue, et un résultat incertain est affiché et noté dans le journal. Le droit de créer ne se vérifie qu'à la première création.
- **Téléchargement** : ton navigateur reçoit une adresse signée valable 5 minutes, après contrôle de ton accès. Elle n'est ni journalisée ni affichée. Un fichier archivé (Glacier) doit d'abord être restauré chez le fournisseur.
- **Recherche** : S3 ne cherche que par début de chemin, l'écran parcourt donc dossier par dossier, 100 éléments à la fois.
- Documentation, relevée le 01/01/2027 : [API S3](https://docs.aws.amazon.com/AmazonS3/latest/API/), [signature V4](https://docs.aws.amazon.com/AmazonS3/latest/developerguide/sig-v4-header-based-auth.html), [noms de bucket](https://docs.aws.amazon.com/AmazonS3/latest/userguide/bucketnamingrules.html), [Cloudflare R2](https://developers.cloudflare.com/r2/api/s3/api/) et [ses jetons](https://developers.cloudflare.com/r2/api/tokens/), [droits Scaleway](https://www.scaleway.com/en/docs/iam/reference-content/permission-sets/).

## Synchronisation des domaines existants

Dans **Domaines > Importer**, DomainPilot croise les inventaires de Gandi, Infomaniak, Scaleway, Hostinger, Cloudflare, Dokploy et Coolify. Il ne fait que lire : aucune zone, route ou réglage n'est modifié chez un fournisseur.

- **Garder synchronisé** relance ce rapprochement après chaque lecture horaire. Le réglage se retrouve dans **Connexions**.
- Les serveurs de noms publics font foi. Une zone Gandi ou Infomaniak qui ne répond plus est détachée de la fiche (copie gardée dans l'historique) ; une zone en service est reliée même si le domaine est acheté ailleurs.
- Les sites reliés sont capturés automatiquement, sauf `www` quand la racine existe et les domaines où les aperçus ont été refusés.
- Chaque site importé est surveillé. Une API ou un WebSocket qui répond 404 à sa racine compte comme disponible, tant qu'il n'a jamais servi de page. Le « 404 page not found » de Traefik est une panne : aucune application ne répond.
- Les domaines déjà présents chez Resend sont associés à leur fiche et visibles dans Messagerie, avec leur état. Rien n'est créé : ni clé, ni entrée DNS, ni expéditeur. « Créer une clé d'envoi » dans l'onglet Messagerie permet ensuite à DomainPilot d'envoyer depuis ce domaine.
- Un domaine décoché, une fiche retirée ou une route détachée ne revient pas. Un import manuel annule ce choix.
- Une destination choisie à la main et un domaine dont une opération est en cours ne sont pas touchés.
- **Sites non suivis** : la fiche d'un domaine liste ceux qui sont en ligne sans être suivis, même si la synchronisation est coupée ou arrêtée par une opération en échec. Ceux d'un serveur sont cochés, sauf s'ils ont été retirés. Ceux qui n'existent que dans la zone sont proposés sans être cochés : une entrée DNS ne prouve pas qu'un site répond. Les noms de messagerie, `_` et `*`, et les adresses privées sont écartés.
- Les adresses techniques `sslip.io`, `nip.io` et `traefik.me` sont ignorées.

| Cloudflare affiché | Signification                                                |
| ------------------ | ------------------------------------------------------------ |
| Protégé            | tous les sites passent par le proxy                          |
| Partiel            | une partie des sites passe par le proxy                      |
| DNS seulement      | zone chez Cloudflare, trafic direct vers le serveur          |
| En attente         | zone créée, serveurs de noms pas encore basculés             |
| Autre compte       | serveurs de noms Cloudflare, zone absente du compte connecté |
| Sans Cloudflare    | DNS géré ailleurs                                            |

Demander le WAF dans l'assistant ajoute l'étape **Passage par Cloudflare** : elle liste les sites concernés et active leur proxy après contrôle du certificat du serveur. Elle s'arrête si la zone est en SSL Flexible, qui ferait tourner le site en boucle. Le WAF n'est « Actif » que si au moins un site passe par le proxy.
