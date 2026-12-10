<?php

declare(strict_types=1);

namespace SickDoggy\MessengerMonitoring\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use UnexpectedValueException;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('messenger_monitoring');
        $root = $treeBuilder->getRootNode();

        if (!$root instanceof ArrayNodeDefinition) {
            throw new UnexpectedValueException('Root node of messenger_monitoring must be an array node');
        }

        $children = $root->children();

        $children->enumNode('policy')
            ->values(['expose_all', 'exclude_all'])
            ->defaultValue('expose_all')
            ->info('Polityka monitorowania: expose_all — wszystkie wiadomości domyślnie monitorowane (#[Exclude] wyłącza); exclude_all — żadna domyślnie (#[Expose] włącza). Atrybut zawsze wygrywa z polityką')
            ->end();

        $children->scalarNode('application')
            ->isRequired()
            ->cannotBeEmpty()
            ->info('Nazwa aplikacji raportującej (rodzicielskiego serwisu); pozwala filtrować dane w store')
            ->end();

        $children->scalarNode('endpoint')
            ->isRequired()
            ->cannotBeEmpty()
            ->info('Base URL store\'a (np. https://store.example.com) — klient dokleja /api/monitors')
            ->end();

        $children->scalarNode('environment')
            ->defaultNull()
            ->info('Opcjonalne środowisko (prod/staging/dev); domyślnie puste')
            ->end();

        $children->scalarNode('api_key')
            ->isRequired()
            ->cannotBeEmpty()
            ->info('Klucz X-Api-Key — wszystkie operacje API store\'a go wymagają')
            ->end();

        $children->floatNode('timeout')
            ->defaultValue(2.0)
            ->end();

        $children->booleanNode('auto_register_bus_middleware')
            ->defaultTrue()
            ->info('Automatyczne dodanie MonitoringMiddleware do wszystkich busów messenger.bus.* (false — rejestracja ręczna w messenger.yaml)')
            ->end();

        $children->scalarNode('process_header_name')
            ->defaultValue('Process-Id')
            ->info('Nazwa nagłówka HTTP, z którego nasłuchująca sekcja czyta processId (np. Process-Id)')
            ->end();

        $workerNode = $children->arrayNode('worker');
        $workerNode
            ->info('Monitoring cyklu życia workerów (opt-in; detekcja crasha = staleness po stronie store\'a)')
            ->addDefaultsIfNotSet();

        $workerChildren = $workerNode->children();

        $workerChildren->booleanNode('enabled')
            ->defaultFalse()
            ->info('Włącza WorkerLifecycleSubscriber (upsert + heartbeats do store\'a)')
            ->end();

        $workerChildren->integerNode('heartbeat_interval')
            ->min(1)
            ->defaultValue(30)
            ->info('Minimalny odstęp między heartbeatami w sekundach (WorkerRunningEvent tickuje ~100 ms)')
            ->end();

        return $treeBuilder;
    }
}
