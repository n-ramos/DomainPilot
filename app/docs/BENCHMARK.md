# Benchmark

Mesuré le 02/01/2027 sur la version 1.10.0, en local. Le serveur de production n'a pas été sollicité.

## Méthode

- **Machine** : Mac M3 Pro, 11 cœurs, 18 Go, Docker sous OrbStack. Un serveur plus modeste sera plus lent.
- **Pile** : images de `compose.production.yaml`, avec `web` (512 Mo), PostgreSQL 18 et Redis 8. `worker` et `scheduler` étaient arrêtés : ils auraient contrôlé des adresses fictives.
- **Outil** : ApacheBench, connexions maintenues et gzip. Après 6 requêtes de chauffe, 100 requêtes une par une, puis 300 avec 10 en parallèle.
- **Session** : compte propriétaire connecté, sauf pour la page de connexion.
- **Portée** : réponse du serveur seule, sans réseau réel ni affichage dans le navigateur.

Une seule série par jeu de données : un écart de quelques millisecondes n'est pas significatif. Aucune réponse en erreur.

## Jeu de démonstration

9 domaines, 12 adresses et 20 172 contrôles de surveillance.

| Page              | Médiane | 95e centile | À 10 en parallèle | 95e centile à 10 |
| ----------------- | ------: | ----------: | ----------------: | ---------------: |
| Connexion         |   12 ms |       15 ms |         198 req/s |            78 ms |
| Vue d'ensemble    |   44 ms |       53 ms |         119 req/s |           114 ms |
| Domaines          |   37 ms |       45 ms |         135 req/s |           101 ms |
| Fiche domaine     |   33 ms |       44 ms |         128 req/s |           117 ms |
| Zone d'un domaine |   34 ms |       40 ms |         147 req/s |           102 ms |
| Zones DNS         |   21 ms |       24 ms |         197 req/s |            82 ms |
| Monitoring        |   29 ms |       34 ms |         161 req/s |            94 ms |
| Journal           |   23 ms |       26 ms |         198 req/s |            78 ms |

## Volume

500 domaines, 994 adresses, 14 762 entrées DNS et 1,4 million de contrôles, soit 30 jours à un contrôle toutes les 30 minutes.

| Page              | Médiane | 95e centile | À 10 en parallèle | 95e centile à 10 |
| ----------------- | ------: | ----------: | ----------------: | ---------------: |
| Connexion         |   12 ms |       14 ms |         200 req/s |            75 ms |
| Vue d'ensemble    |   71 ms |       83 ms |          72 req/s |           184 ms |
| Domaines          |   45 ms |       53 ms |         102 req/s |           139 ms |
| Fiche domaine     |   33 ms |       40 ms |         131 req/s |           111 ms |
| Zone d'un domaine |   31 ms |       47 ms |         106 req/s |           133 ms |
| Zones DNS         |   47 ms |       56 ms |         102 req/s |           135 ms |
| Monitoring        |   44 ms |       53 ms |         117 req/s |           118 ms |
| Journal           |   23 ms |       27 ms |         187 req/s |            86 ms |

## Depuis la 1.8.0

Médianes stables : de 1 ms plus rapide à 5 ms plus lent selon la page, ce qu'une seule série ne permet pas de distinguer du bruit.

## Effet de la 1.8.0

Mesures d'origine, non refaites.

Avec 500 domaines, médiane une requête à la fois, puis 95e centile à 10 en parallèle :

| Page           |  1.7.0 | 1.8.0 | 1.7.0 à 10 | 1.8.0 à 10 |
| -------------- | -----: | ----: | ---------: | ---------: |
| Vue d'ensemble | 185 ms | 67 ms |   1 136 ms |     168 ms |
| Zones DNS      | 282 ms | 46 ms |     709 ms |     117 ms |
| Monitoring     | 335 ms | 44 ms |   1 269 ms |     324 ms |

- **Monitoring** et **Vue d'ensemble** lisent un total par jour et par adresse (`check_days`), tenu à jour à chaque contrôle, au lieu de relire 30 jours de mesures.
- **Monitoring** et **Zones DNS** affichent 50 lignes par page. La recherche de zones porte sur toutes les zones.

## Ressources

| Mesure                                      | Valeur                        |
| ------------------------------------------- | ----------------------------- |
| Mémoire après la série, `web`               | 111 à 140 Mo                  |
| Mémoire après la série, PostgreSQL          | 75 Mo avec 500 domaines       |
| Mémoire après la série, Redis               | 6 Mo                          |
| Base avec 500 domaines                      | 218 Mo                        |
| Image de l'application                      | 737 Mo                        |
| Image du service de capture, avec Chromium  | 922 Mo                        |
| JavaScript de la première visite, compressé | 167 Ko pour la vue d'ensemble |
| CSS, compressé                              | 18 Ko                         |

Tailles du JavaScript et du CSS relevées sur la 1.7.0, non remesurées.

## Non mesuré

Serveur de production, captures Chromium, opérations en file d'attente, surveillance pendant l'affichage des pages et temps de rendu dans le navigateur.
