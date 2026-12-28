<?php

declare(strict_types=1);

namespace DevWizard\Textify\Routing;

enum RoutingStrategy: string
{
    case Failover = 'failover';
    case RoundRobin = 'round_robin';
    case Weighted = 'weighted';
}
