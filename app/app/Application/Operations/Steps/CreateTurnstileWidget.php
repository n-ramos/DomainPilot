<?php

namespace App\Application\Operations\Steps;

use App\Application\Operations\Result;
use App\Application\Operations\Step;
use App\Infrastructure\Connectors\Connectors;
use App\Models\Domain;
use App\Models\OperationStep;

final class CreateTurnstileWidget extends Step
{
    public function run(OperationStep $step, Domain $domain): Result
    {
        $connection = $this->connection($step, $domain);
        $cf = Connectors::cloudflare($connection);
        $name = 'DomainPilot · '.$domain->fqdn;
        $found = $cf->findWidget($name);
        $widget = $found ? $cf->widget($found['sitekey']) : $cf->createWidget($name, [$domain->fqdn]);

        $domain->setService('turnstile', 'action_required', 'Intégration requise dans l’application.', ['sitekey' => $widget['sitekey'], 'connection_id' => $connection->id, 'domains' => $widget['domains'] ?? [$domain->fqdn]], $widget['secret'] ?? null);

        return Result::done('Widget prêt. Il reste à l’intégrer et à valider les jetons côté serveur.');
    }
}
