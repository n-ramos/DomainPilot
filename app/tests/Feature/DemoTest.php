<?php

use App\Models\Domain;
use App\Models\Operation;
use Database\Seeders\DatabaseSeeder;

// Le jeu de démonstration passe par le vrai plan et les vraies étapes : une règle changée peut le bloquer.
it('prépare le jeu de démonstration de bout en bout', function () {
    $this->seed(DatabaseSeeder::class);
    expect(Domain::count())->toBeGreaterThan(8)
        ->and(Operation::whereNotIn('status', ['succeeded'])->count())->toBe(1);
});
