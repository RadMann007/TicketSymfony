<?php

use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__.'/../vendor/autoload.php';

new Dotenv()->bootEnv(__DIR__.'/../.env');

$kernel = new Kernel('dev', true);
$kernel->boot();

$entityManager = $kernel->getContainer()->get('doctrine')->getManager();

if (!$entityManager instanceof EntityManagerInterface) {
    throw new RuntimeException('Le gestionnaire d\'entités Doctrine n\'a pas pu être chargé.');
}

return $entityManager;
