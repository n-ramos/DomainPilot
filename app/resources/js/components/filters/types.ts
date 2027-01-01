export type FilterGroup = {
    key: string;
    label: string;
    /** Libellé de l'absence de filtre, « Tous » par défaut. */
    all?: string;
    options: { value: string; label: string }[];
};
