# Tests exécutés

Exécutés le 02/01/2027 sur macOS (Apple Silicon, OrbStack). Ces tests n'appellent aucun fournisseur réel : les réponses sont simulées et les domaines sont en `.test`. Seule exception réseau, `https://example.com` a servi à éprouver le service de capture.

## Résultats

Version 1.10.0. La CI GitHub Actions (`.github/workflows/ci.yml`) rejoue ces contrôles à chaque PR et sur `main`, sauf `composer audit` et `npm audit`, lancés le 02/01/2027 :

| Contrôle                                              | Résultat                                                |
| ----------------------------------------------------- | ------------------------------------------------------- |
| Pest                                                  | 789 tests, 4 490 assertions, réussis                    |
| PHPStan et Pint                                       | 0 erreur                                                |
| vue-tsc, format et règles de l'interface, compilation | réussis                                                 |
| Service de rendu (Node, avec Chromium)                | 4 sur 4                                                 |
| Playwright                                            | 46 sur 46, dont axe WCAG 2.2 A et AA en clair et sombre |
| `composer audit` et `npm audit`                       | aucune vulnérabilité connue                             |

Pile de production locale reconstruite et démarrée le 02/01/2027, tous services sains. Une sauvegarde y a été restaurée, puis une archive abîmée refusée : dans les deux cas, données intactes et tâches de fond relancées. La CI rejoue cet essai.

Non rejoué depuis le premier audit : `composer setup` sur une copie du projet.

## Couverture

Mesurée le 02/01/2027 avec PCOV : **99,6 % des instructions PHP de `app/app/`** (4 885 sur 4 906). L'interface Vue, le service de capture et les parcours Playwright n'y sont pas comptés.

| Partie                                 | Couverture |
| -------------------------------------- | ---------: |
| DNS (`Application/Dns`)                |      100 % |
| Règles métier (`Domain`)               |      100 % |
| Planification (`Application/Planning`) |      100 % |
| Contrôleurs et requêtes (`Http`)       |      100 % |
| Opérations (`Application/Operations`)  |     99,8 % |
| Connecteurs et démo (`Infrastructure`) |     99,1 % |

Sur les 21 instructions restantes, 14 sont dans les connecteurs et leurs doubles de démonstration. Une ligne couverte a été exécutée par un test, ce qui ne prouve pas que tous ses cas sont vérifiés.

La CI échoue sous 98 %. Pour la refaire, avec l'extension PCOV chargée :

```bash
vendor/bin/pest --parallel --coverage --min=98
```

## Scénarios de RECETTE.md

| N°  | Couverture                                                                                                          | Preuve                                                          |
| --- | ------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------- |
| 1   | Réservation seule, devis expiré, réponse perdue, pas de second achat, retrait de fiche refusé                       | `PurchaseTest`, `ConnectorContractTest`, `parcours.spec`        |
| 2   | Import, migration incomplète, zone non déléguée, dérive, SPF, CNAME, sous-délégation, retour arrière                | `ZoneTest`, `SetupTest`, `DnsTest`, `CoverageTest`, `zone.spec` |
| 3   | Trois serveurs, déplacement d'une seule route, détachement et reprise                                               | `CoverageTest`, `SetupTest`                                     |
| 4   | Resend en réception mixte, DKIM, clé limitée. Désactivation sans suppression des MX : **non testée**                | `MailTest`, `parcours.spec`                                     |
| 5   | Turnstile non intégré, OAuth révoqué, propagation lente, 429                                                        | `SetupTest`, `WatchTest`, `MailTest`, `CoverageTest`            |
| 6   | Cache des aperçus, expiration à 24 h, versions, webhook dupliqué, différences. Aucune suppression manuelle n'existe | `WatchTest`, `CoverageTest`, `parcours.spec`, tests du rendu    |
| 7   | Cibles privées, redirections, cloisonnement, secrets                                                                | `SecurityTest`, `HardeningTest`, `WatchTest`, `acces.spec`      |
| 8   | Clavier, focus, sombre, mobile. Comparaison à la maquette : visuelle seulement                                      | `interface.spec`, `acces.spec`, captures relues                 |

## Pile de production

Démarrée avec `compose.production.yaml` et des secrets jetables, puis supprimée.

- Migration, puis tous les services sains. Racine en lecture seule, utilisateur sans privilège, caches Laravel actifs.
- Propriétaire créé en ligne de commande. Données de démonstration refusées, `/register` en 404, `/horizon` interdit aux anonymes.
- Capture de `example.com` réussie. Base interne, service `web`, métadonnées cloud et boucle locale refusées. Aucune sortie directe depuis Chromium.
- Sauvegarde chiffrée, contrôle, restauration après suppression volontaire, archive altérée refusée.
- Redémarrage de tous les conteneurs : base et fichiers conservés.

Le correctif de session ci-dessous est postérieur à cet essai. Il est couvert par Pest et Playwright. Le 01/01/2027, les images 1.7.0 ont été reconstruites et la pile démarrée en local : services sains, migrations passées, page de connexion servie, `sharp` 0.35.6 fonctionnel.

## Défauts trouvés par ces essais et corrigés

- Une image en cours de chargement pouvait écraser la session et renvoyer à l'accueil après la confirmation d'identité.
- Le profil seccomp de Chromium bloquait son démarrage sur un Docker récent, puis son bac à sable sans capacités Linux.
- Le nom de l'espace de travail était figé dans l'en-tête.

## Non exécuté

- Désactivation de Resend, rotation d'une clé d'envoi, suppression d'un widget Turnstile et quotas d'envoi journalier et mensuel.
- Mise à jour depuis l'application sur un vrai Dokploy : sauvegarde et redéploiement simulés.
- Deux processus réels sur le même domaine : les verrous sont testés dans un seul.
- Vraie cérémonie de clé d'accès : la clé est posée en base par le test.
- Achat réel, et appels à Scaleway, Hostinger, Coolify, Resend, Google et un stockage S3 avec de vrais comptes. Cloudflare, Infomaniak, Gandi et Dokploy ont été essayés à la main par l'auteur, hors de cette série.
- Chromium sous Ubuntu avec la restriction AppArmor active : la CI la lève.
- Safari, Firefox, lecteur d'écran et appareils physiques.
- Test de charge du serveur de production : seule une [mesure locale](BENCHMARK.md) existe.

## Captures

Données de démonstration, version 1.10.0. Haut de page seulement pour les écrans longs. Bureau en 1440 px, mobile en 390 px ; vue d'ensemble et zone aussi en 768 et 1920 px.

| Écran                 | Bureau                                                                             | Mobile                                                               |
| --------------------- | ---------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| Vue d'ensemble        | [clair](captures/dash-1440.jpg), [sombre](captures/dash-1440-dark.jpg)             | [clair](captures/dash-390.jpg), [sombre](captures/dash-390-dark.jpg) |
| Domaines              | [voir](captures/domaines-1440.jpg)                                                 | [voir](captures/domaines-390.jpg)                                    |
| Assistant             | [voir](captures/wizard-1440.jpg)                                                   | [voir](captures/wizard-390.jpg)                                      |
| Suivi d'une opération | [voir](captures/op-1440.jpg)                                                       | [voir](captures/op-390.jpg)                                          |
| Fiche                 | [voir](captures/fiche-1440.jpg)                                                    | [voir](captures/fiche-390.jpg)                                       |
| Routes                | [voir](captures/routes-1440.jpg)                                                   | [voir](captures/routes-390.jpg)                                      |
| Messagerie            | [voir](captures/mail1-1440.jpg)                                                    | [voir](captures/mail1-390.jpg)                                       |
| Protection            | [clair](captures/protection-1440.jpg), [sombre](captures/protection-1440-dark.jpg) | [voir](captures/protection-390.jpg)                                  |
| Search Console        | [voir](captures/seo-1440.jpg)                                                      | [voir](captures/seo-390.jpg)                                         |
| Monitoring            | [voir](captures/moni1-1440.jpg)                                                    | [voir](captures/moni1-390.jpg)                                       |
| Zone DNS              | [clair](captures/zone-1440.jpg), [sombre](captures/zone-1440-dark.jpg)             | [voir](captures/zone-390.jpg)                                        |
| Aperçu                | [voir](captures/apercu-1440.jpg)                                                   | [voir](captures/apercu-390.jpg)                                      |
| Connexions            | [voir](captures/connexions-1440.jpg)                                               | [voir](captures/connexions-390.jpg)                                  |
| Serveurs              | [voir](captures/serveurs-1440.jpg)                                                 | [voir](captures/serveurs-390.jpg)                                    |
| Stockage              | [voir](captures/stockage-1440.jpg)                                                 | [voir](captures/stockage-390.jpg)                                    |
| Journal               | [voir](captures/journal-1440.jpg)                                                  | [voir](captures/journal-390.jpg)                                     |
| Espace de travail     | [voir](captures/espace-1440.jpg)                                                   | [voir](captures/espace-390.jpg)                                      |
