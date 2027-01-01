# Signaler une faille

DomainPilot garde des jetons capables de modifier des DNS et d'acheter des domaines. **N'ouvre pas de ticket public pour une faille.**

Utilise le [signalement privé de GitHub](https://github.com/n-ramos/DomainPilot/security/advisories/new), ou écris à contact@nicolas-r.fr, avec :

- la version, affichée en bas du menu ;
- les étapes pour reproduire, sur les données de démonstration si possible ;
- ce qu'un attaquant peut obtenir.

N'envoie ni jeton réel, ni sauvegarde, ni `APP_KEY`. Masque les adresses et les noms de domaine.

Projet personnel : je réponds dès que possible, sans délai garanti. Laisse-moi publier un correctif avant d'en parler publiquement.

## Versions suivies

Seule la dernière version publiée reçoit des correctifs.

## Si un jeton a fuité

1. Révoque-le chez le fournisseur : le retirer de DomainPilot ne suffit pas.
2. Crée-en un nouveau avec les [droits minimaux](app/docs/CONNECTEURS.md) et remplace-le dans **Connexions**.
3. Si `APP_KEY` est concernée, change-la ([EXPLOITATION.md](app/docs/EXPLOITATION.md#changer-app_key)) et renouvelle tous les jetons.
