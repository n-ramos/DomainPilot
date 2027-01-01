# Contribuer

## Démarrer

Installe l'application avec [INSTALLATION.md](INSTALLATION.md). Aucun vrai compte n'est nécessaire : les fournisseurs sont simulés sur des hôtes en `.sim.test`, et un test qui viserait un autre hôte échoue.

En proposant une PR, tu acceptes que ta contribution soit publiée sous licence [AGPL-3.0](../LICENSE). Une faille se signale en privé : voir [SECURITY.md](../../SECURITY.md).

## Contrôler son travail

| Contrôle            | Commande, depuis `app/`                                         |
| ------------------- | --------------------------------------------------------------- |
| Tests PHP, rapides  | `php artisan test --parallel --processes=4`                     |
| Un seul fichier     | `php artisan test tests/Feature/ConnectorContractTest.php`      |
| Style et types PHP  | `composer lint:check` et `composer types:check`                 |
| Interface           | `npm run check`, `npm run types:check`, `npm run build`         |
| Parcours navigateur | `npm run build` puis `npx playwright test`, port 8010 libre     |
| Service de rendu    | `CHROMIUM_PATH=<chemin de Chromium> npm --prefix renderer test` |

- Deux suites lancées en même temps ont besoin de deux bases : `createdb` puis `DB_DATABASE=domainpilot_test_moi` devant la commande.
- Sans `CHROMIUM_PATH`, la seule vraie capture est ignorée alors que la suite paraît verte.
- La CI rejoue ces contrôles à chaque PR et refuse une couverture PHP sous 98 %. Ils sont obligatoires pour fusionner dans `main`. En cas d'échec d'un parcours navigateur, captures et traces sont jointes au passage pendant 7 jours.

## Où mettre quoi

| Dossier                            | Contenu                                                                                  |
| ---------------------------------- | ---------------------------------------------------------------------------------------- |
| `app/Domain`                       | règles sans base ni réseau : noms de domaine, entrées DNS, validation, comparaison, BIND |
| `app/Application/Planning`         | transforme une demande en plan lisible, avec ses blocages et avertissements              |
| `app/Application/Operations`       | exécute un plan approuvé, étape par étape                                                |
| `app/Application`, autres dossiers | zones, découverte, surveillance, aperçus, notifications                                  |
| `app/Infrastructure/Connectors`    | un dossier par fournisseur                                                               |
| `app/Infrastructure/Net`           | appels vers une adresse choisie par l'utilisateur, avec blocage des réseaux privés       |
| `app/Infrastructure/Demo`          | simulateur commun ; le double de chaque fournisseur est dans son dossier                 |
| `resources/js`                     | interface ; `actions/`, `routes/` et `wayfinder/` sont générés, ne les modifie pas       |

**Une écriture chez un fournisseur passe toujours par une opération.** Le `Planner` crée les étapes, l'utilisateur approuve, puis `Runner` les exécute avec un verrou par domaine. Une étape hérite de `Step`, est déclarée dans `Runner::HANDLERS` et renvoie un `Result` :

- `done` : terminé ;
- `wait` : attente normale, reprise plus tard ;
- `action` : quelqu'un doit agir ou approuver, avec un `diff_hash` si l'accord porte sur un contenu précis ;
- `fail` : arrêt, les étapes réussies restent en place.

Une étape doit pouvoir être relancée à tout moment : elle relit l'état distant avant d'écrire. Les zones ne s'écrivent que par `ZoneService`.

## Ajouter un fournisseur par une PR

Pour un registrar ou un DNS : deux lignes à ajouter dans le registre, deux fichiers à créer, une section de documentation et une ligne dans le tableau du README. L'écran Connexions, l'assistant, les devis, la découverte et les tests communs suivent le registre.

1. **Le connecteur**, `app/Infrastructure/Connectors/Nordreg/Nordreg.php`. Il hérite de `Connector` et remplit `Registrar`, `DnsProvider` ou les deux, ou `Platform` pour un serveur d'applications. Note l'adresse et la date de la documentation officielle lue.
2. **Le double**, `NordregDemo.php` dans le même dossier. Il répond au format de la vraie API ; son nom est celui du connecteur suivi de `Demo`.
3. **Le registre** : importe la classe et ajoute `'nordreg' => Nordreg::class` dans `Connectors::MAP`. Cette clé est enregistrée en base : elle ne se renomme plus.
4. **Le contrat** : lance `ConnectorContractTest`. Il s'applique de lui-même au nouveau fournisseur. Ajoute un test à part seulement pour un format propre à cette API.
5. **La documentation** : une section dans [CONNECTEURS.md](CONNECTEURS.md), avec les droits minimaux et ce que l'API ne fait pas. Dans le tableau du README, son essai réel vaut « simulé » tant que personne ne l'a fait.

**Un serveur d'applications** (`Platform`) demande en plus son libellé dans `PLATFORMS` (`resources/js/lib/format.ts`), son nom dans le type `Platform` (`resources/js/types/domain.ts`) et `emptyService()` dans le double. Le webhook de déploiement ne reconnaît que les formats de Dokploy et Coolify : complète `WebhookController` si le tien diffère.

**Un stockage compatible S3** ne demande aucun code. Un autre protocole n'est pas prévu.

### Exemple : un registrar sans DNS

Fournisseur fictif. Ces deux fichiers passent le contrat tels quels.

```php
<?php

namespace App\Infrastructure\Connectors\Nordreg;

use App\Infrastructure\Connectors\ApiException;
use App\Infrastructure\Connectors\Connector;
use App\Infrastructure\Connectors\Registrar;

/** https://api.nordreg.example/docs — relevé le JJ/MM/AAAA. */
final class Nordreg extends Connector implements Registrar
{
    protected const NAME = 'Nordreg';

    public const BASE = 'https://api.nordreg.example/v1';

    public const LABEL = 'Nordreg';

    public const TEXT = 'Domaines, prix et serveurs de noms.';

    public const HELP = 'Une clé d’API Nordreg limitée aux domaines.';

    public const DOCS = 'https://api.nordreg.example/docs';

    public const FIELDS = [
        'token' => ['label' => 'Jeton d’API', 'secret' => true],
    ];

    public function test(): array
    {
        $this->call('GET', '/domains');

        return [
            'domains' => self::yes(),
            'availability' => self::yes(),
            'purchase' => self::yes('Paiement par compte prépayé.'),
            'nameservers' => self::yes(),
            'dnssec' => self::no('L’API n’accepte pas de DS externe.'),
        ];
    }

    public function inventory(): array
    {
        return ['domains' => $this->domains()];
    }

    public function domains(): array
    {
        return array_map($this->normalize(...), $this->call('GET', '/domains')->json('items'));
    }

    public function domain(string $fqdn): ?array
    {
        try {
            return $this->normalize($this->call('GET', "/domains/{$fqdn}")->json());
        } catch (ApiException $e) {
            if ($e->kind === 'not_found') {
                return null;
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normalize(array $d): array
    {
        return ['fqdn' => $d['name'], 'expires_at' => $d['expires'], 'auto_renew' => $d['renew'] ?? null, 'nameservers' => $d['ns'], 'privacy' => null];
    }

    public function check(string $fqdn): array
    {
        $d = $this->call('GET', '/check', ['name' => $fqdn])->json();

        return [
            'available' => $d['free'], 'premium' => false, 'currency' => 'EUR',
            'first_year' => $d['price'] ?? null, 'renewal' => $d['renewal'] ?? null, 'privacy_price' => null, // null : inconnu, jamais zéro
            'taxes_included' => true, 'tax_rate' => null, 'note' => 'Confidentialité à vérifier chez Nordreg.',
        ];
    }

    public function order(string $fqdn, array $quote, bool $privacy): void
    {
        // Un seul appel, le dernier. Aucune reprise ici : un délai dépassé doit remonter tel quel.
        $this->call('POST', '/orders', ['name' => $fqdn, 'price' => $quote['first_year']]);
    }

    public function orderStatus(string $fqdn): string
    {
        return $this->domain($fqdn) !== null ? 'registered' : 'absent';
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        $this->call('PUT', "/domains/{$fqdn}/ns", ['ns' => $nameservers]);
    }

    public function dsRecords(string $fqdn): array
    {
        return [];
    }

    public function addDs(string $fqdn, array $key): void
    {
        throw new ApiException('unsupported', 'Nordreg : l’API ne permet pas d’ajouter un DS externe.');
    }
}
```

```php
<?php

namespace App\Infrastructure\Connectors\Nordreg;

use App\Infrastructure\Demo\DemoApi;
use Psr\Http\Message\RequestInterface;

final class NordregDemo extends DemoApi
{
    /** Repère la commande payante dans le journal du simulateur. */
    public const ORDER = '#^POST nordreg\.sim\.test/v1/orders$#';

    public function handle(string $m, string $p, array $q, array $b, RequestInterface $r): array
    {
        $mine = array_filter($this->s['registrar'], fn ($d) => $d['at'] === 'nordreg');
        $show = fn (string $f, array $d) => ['name' => $f, 'expires' => $d['expires'], 'renew' => $d['autorenew'], 'ns' => $d['ns']];
        if ($p === '/v1/domains') {
            return [200, ['items' => array_map($show, array_keys($mine), $mine)]];
        }
        if ($p === '/v1/check') {
            $free = ! isset($this->s['registrar'][$q['name']]) && ! in_array($q['name'], $this->s['taken'], true);

            return [200, ['free' => $free] + ($free ? ['price' => 10.0, 'renewal' => 15.0] : [])];
        }
        if ($p === '/v1/orders') {
            $this->s['orders'][] = $b['name'];
            $this->register($b['name'], 'nordreg', ['ns1.nordreg.example']);

            return [201, []];
        }
        if (preg_match('#^/v1/domains/([^/]+)(/ns)?$#', $p, $x) && isset($mine[$x[1]])) {
            if ($m === 'PUT') {
                $this->s['registrar'][$x[1]]['ns'] = $b['ns'];
            }

            return [200, $show($x[1], $this->s['registrar'][$x[1]])];
        }

        return [404, ['message' => 'Not found']];
    }
}
```

### Ce qu'il faut savoir

- **Champs** : `secret: true` chiffre la valeur dans `credentials` et la masque dans les erreurs. `base_url` va dans sa colonne. Le reste va dans `meta`. Autres options : `optional`, `type`, `hint`, `placeholder`, `rules`. Noms réservés : `provider`, `name`, `owner`, `hook`, `access_token`, `refresh_token`, `expires_at`.
- **Inventaire** : `inventory()` renvoie `domains`, au format de `domains()`, et pour un serveur `servers` et `services`, comme Dokploy.
- **Pagination** : lis toutes les pages et ajoute un test à deux pages. Le contrat ne peut pas voir une liste tronquée.
- **Erreurs** : ne transforme en « absent » que la réponse « introuvable ». Le contrat coupe chaque lecture et chaque écriture pour le vérifier.
- **Capacités** : `test()` annonce chaque capacité attendue, même refusée, avec sa raison. Les libellés viennent de `Connector::CAPABILITIES`.
- **Autre authentification** : redéfinis `http()` en partant de `parent::http()`, pour garder les délais et le refus des redirections, et `authorized()` dans le double.
- **Titulaire** : `OWNER = true` affiche son formulaire, au format de Gandi.
- **Zones DNS** : passe chaque entrée lue à `readable()`. Celles que DomainPilot ne sait pas reproduire, comme `ALIAS`, bloquent ainsi une migration au lieu de disparaître. `NAMESERVERS` reconnaît les serveurs de noms du fournisseur. `stored()` renvoie l'entrée telle qu'il la gardera (TTL borné, commentaire perdu) ; sans cela, une reprise prend sa propre écriture pour une modification externe. Le double fournit `emptyZone()`. Si les valeurs de même nom et de même type partagent un TTL, déclare `SHARED_TTL = true`, comme Gandi.
- **Limite** : un fournisseur DNS peut être importé et modifié, mais une migration ne vise que Cloudflare et ne copie que depuis le registrar ou un export.

### Ce qu'une relecture humaine doit vérifier

Le contrat compare l'adaptateur à son double. Il ne prouve pas que le double ressemble à la vraie API.

- **`order()`** contient un seul appel irréversible, sans nouvelle tentative. Un délai dépassé remonte tel quel : `PurchaseDomain` cherche alors la commande au lieu de la renvoyer.
- **`ApiException` avec `sent: false`** sert uniquement si la vraie commande n'est pas partie, par exemple après un contrôle préalable en échec. Utilisé à tort, il provoque un double achat.
- **`orderStatus()`** renvoie `absent` seulement quand le registrar répond que le domaine n'existe pas. Une panne reste une erreur.
- **Prix** : une valeur inconnue vaut `null`, jamais zéro.
- **Secrets** : tout champ sensible porte `secret: true`, et aucune surcharge de `error()` ne recopie la réponse brute.
- **Un essai en lecture seule avec un vrai compte**, attesté par l'auteur de la PR avec sa date, sans donnée du compte. À défaut, le connecteur peut être fusionné avec le statut « simulé ». Ne demande jamais le jeton de quelqu'un. La première écriture se fait sur un domaine sans enjeu.

## Ce qui n'est pas abstrait, volontairement

- **Cloudflare** : proxy, WAF, HTTPS et Turnstile n'ont qu'une implémentation et des règles propres. Une interface commune serait inventée.
- **La mise à jour et la sauvegarde de DomainPilot**, lancées depuis l'interface, ne passent que par Dokploy. Le contrat `Platform`, rempli par Dokploy et Coolify, couvre les applications, les routes, les variables et les déploiements.
- **Resend et Google** : un seul service d'envoi et un seul moteur, imposés par le produit.
- **La garde contre le double achat** reste dans `PurchaseDomain`, jamais dans un connecteur.

## Publier

La version affichée dans la barre latérale vient de `package.json`. Avant chaque mise en ligne, depuis `app/` :

```bash
npm version minor --no-git-tag-version
```

`minor` pour une nouveauté, `patch` pour une correction, puis `npm run build`. La suite est dans [DOKPLOY.md](DOKPLOY.md).
