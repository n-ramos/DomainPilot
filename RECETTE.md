# Scénarios de validation

Exécuter en environnement local avec fournisseurs simulés, domaines réservés .test, temps contrôlé et données jetables. Tester en Pest et Playwright. Produire un bilan vérifié par parcours, captures bureau/mobile et commandes reproductibles.

1. Réserver exemple.test sans serveur et sans mail. Rafraîchir puis redémarrer les conteneurs. Une seule fiche, zéro déploiement ou capture. Simuler devis expiré et réponse de commande perdue. Aucun deuxième paiement.
2. Importer projet.test avec MX existants, SPF, deux TXT et DS. Bloquer une migration incomplète. Prévisualiser le diff, simuler une modification concurrente et exiger une nouvelle validation. Tester proxy interdit pour mail, SPF en double, conflit CNAME, sous-délégation et rollback.
3. Associer la racine au serveur A, api au B, staging au C. Déplacer api uniquement et vérifier que les autres routes et entrées restent identiques. Tester le détachement sans suppression de l’application.
4. Activer Resend en mode mixte. Préserver la réception, vérifier DKIM et le retour. Simuler une clé limitée à l’envoi puis la reprise manuelle. Tester la désactivation sans suppression des MX.
5. Turnstile créé mais validation absente, Search Console désactivée, OAuth révoqué, propagation lente, erreur 429. Les états restent fidèles et aucun succès fictif.
6. Charger la grille dix fois. Zéro accès direct aux sites et au plus un job par cible et format. Vérifier expiration à 24 h, webhook dupliqué, 5 versions après 6 succès, site hors ligne, diff mobile, masque dynamique, historique et suppression.
7. Vérifier le refus des cibles privées, des redirections interdites et des accès interprojets avec des doubles de test isolés. Aucune clé dans les réponses, logs ou artefacts.
8. Comparer visuellement les écrans à la maquette, tester clavier, thème sombre, états vides et navigation mobile. Vérifier qu’aucune commande visible n’est sans effet.
