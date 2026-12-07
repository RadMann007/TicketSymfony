<?php

namespace App;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Planifie le rappel quotidien des échéances à 8 h (Europe/Paris).
 *
 * En production, le scheduler n'exécute rien tout seul : un worker Messenger
 * doit consommer la file `scheduler_default` :
 *
 *     php bin/console messenger:consume scheduler_default --time-limit=3600
 */
#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return new SymfonySchedule()
            ->stateful($this->cache) // ensure missed tasks are executed
            ->processOnlyLastMissedRun(true) // ensure only last missed task is run
            ->add(RecurringMessage::cron(
                '0 8 * * *',
                new RunCommandMessage('app:tickets:remind-deadlines'),
                new \DateTimeZone('Europe/Paris'),
            ));
    }
}
