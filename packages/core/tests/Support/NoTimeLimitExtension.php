<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests\Support;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Some services raise the PHP time limit for long requests (e.g. set_time_limit(120) for a
 * gallery sync). In the test run that limit stays active for the rest of the suite, so a slow
 * CI runner hits "Maximum execution time exceeded" in an unrelated later test. Lift the
 * limit again after every test.
 */
final class NoTimeLimitExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements FinishedSubscriber {
            public function notify(Finished $event): void
            {
                set_time_limit(0);
            }
        });
    }
}
