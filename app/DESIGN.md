# Charte DomainPilot

Extraite de la maquette d'origine, non publiée. Les jetons vivent dans `resources/css/app.css` sous les mêmes noms.

## World

Un poste de pilotage calme pour un développeur freelance : dense, précis, rassurant. On y lit un état en trois secondes et on n'y déclenche rien sans l'avoir vu.

## Typography

- Inter Variable pour toute l'interface, JetBrains Mono Variable pour les valeurs DNS et les clés. Chargées par `@fontsource-variable/*` et servies par l'application, sans appel externe.
- Échelle : 11 (étiquette), 12 (secondaire), 13 (contrôles, tableaux), 14 (corps), 17 (titre de panneau), 27 (mesure), 28 (titre de page, 24 sous 640 px).
- Graisses : 400 texte, 500 contrôles, 600 titres de section, 650 titres de page et mesures.

## Color

| Jeton                | Clair             | Sombre            | Usage                                  |
| -------------------- | ----------------- | ----------------- | -------------------------------------- |
| `--background`       | #fbfcfc           | #141719           | fond de page, à peine teinté           |
| `--card`             | #ffffff           | #181c1e           | panneaux, dialogues                    |
| `--foreground`       | #191d21           | #edf3f4           | texte                                  |
| `--muted-foreground` | #5f6871           | #abb4bd           | texte secondaire                       |
| `--border`           | #e4e6e9           | #303639           | séparations                            |
| `--input`            | #8b949d           | #6d777f           | contour des champs, 3:1 minimum        |
| `--soft`             | #f5f7f8           | #1c2023           | barre latérale, en-têtes de tableau    |
| `--hover`            | #edf0f2           | #262c2f           | survol                                 |
| `--primary` (accent) | #08775e           | #08775e           | une seule action principale par écran  |
| `--brand` / `--mint` | #08765e / #e7f6ef | #66deba / #153831 | élément actif, état sain               |
| `--destructive`      | #b3261e           | #b3362e           | suppression, teinte à 160° de l'accent |

Pas de violet, pas de dégradé, pas d'emoji. La couleur porte un état, jamais une décoration.

## Petits textes

12 px sur ordinateur, 13 px sur téléphone (`--text-xs`). Étiquettes et légendes : 11 px, puis 12 px. Un lien court reçoit `tap`, qui agrandit sa zone tactile sans changer son aspect.

## Radii

6 px étiquettes, 8 px boutons et champs, 10 px vignettes, 13 px panneaux et dialogues.

## Spacing

Base 4 px. Échelle : 4, 8, 12, 16, 20, 24, 32. Panneau 20 px (16 sous 640 px), page 32 px, entre panneaux 20 px. Largeur utile maximale 1450 px.

## States

- Survol (hover) : `--hover` pour les contrôles neutres, `--primary-hover` pour l'action principale.
- Focus : anneau de 2 px `--ring`, toujours visible au clavier.
- Désactivé (disabled) : opacité 60 %, avec la raison écrite à côté.
- Écran tactile : cible de 44 px (`pointer-coarse`).

## Status and badges

| État        | Texte sur teinte                  | Clair | Sombre |
| ----------- | --------------------------------- | ----- | ------ |
| Sain        | `--brand` sur `--mint`            | 5.0:1 | 7.7:1  |
| À vérifier  | `--warn` sur `--warn-soft`        | 5.6:1 | 8.0:1  |
| En échec    | `--danger` sur `--danger-soft`    | 5.7:1 | 7.3:1  |
| Information | `--info` sur `--info-soft`        | 6.5:1 | 7.6:1  |
| Neutre      | `--muted-foreground` sur `--soft` | 5.3:1 | 7.8:1  |

Un état est toujours écrit, la couleur ne fait que l'accompagner.

## Voice

Tutoiement, phrases courtes, verbe d'action sur les boutons. Une erreur dit ce qui s'est passé et quoi faire. Ce qui est fait par l'utilisateur dans son application est annoncé « intégration requise », jamais « actif ».
