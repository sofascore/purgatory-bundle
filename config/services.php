<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Sofascore\PurgatoryBundle\Cache\Configuration\CachedConfigurationLoader;
use Sofascore\PurgatoryBundle\Cache\Configuration\ConfigurationLoader;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\AssociationResolver;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\EmbeddableResolver;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\ExpressionLanguage\InverseRelationExpressionTransformer;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\InverseValuesBuilder\CompoundInverseValuesBuilder;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\InverseValuesBuilder\DynamicInverseValuesBuilder;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\InverseValuesBuilder\ExpressionInverseValuesBuilder;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\InverseValuesBuilder\PropertyInverseValuesBuilder;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\MethodResolver;
use Sofascore\PurgatoryBundle\Cache\PropertyResolver\PropertyResolver;
use Sofascore\PurgatoryBundle\Cache\RouteMetadata\AttributeMetadataProvider;
use Sofascore\PurgatoryBundle\Cache\RouteMetadata\YamlMetadataProvider;
use Sofascore\PurgatoryBundle\Cache\Subscription\PurgeSubscriptionProvider;
use Sofascore\PurgatoryBundle\Cache\TargetResolver\ForGroupsResolver;
use Sofascore\PurgatoryBundle\Cache\TargetResolver\ForPropertiesResolver;
use Sofascore\PurgatoryBundle\Cache\TargetResolver\ForResponseGroupsResolver;
use Sofascore\PurgatoryBundle\Command\DebugCommand;
use Sofascore\PurgatoryBundle\Debug\ContextFormatter;
use Sofascore\PurgatoryBundle\Doctrine\DBAL\Middleware;
use Sofascore\PurgatoryBundle\Listener\EntityChangeListener;
use Sofascore\PurgatoryBundle\Listener\EntityChangePurgeSwitcher;
use Sofascore\PurgatoryBundle\Listener\EntityChangePurgeSwitcherInterface;
use Sofascore\PurgatoryBundle\Purger\AsyncPurger;
use Sofascore\PurgatoryBundle\Purger\InMemoryPurger;
use Sofascore\PurgatoryBundle\Purger\Messenger\PurgeMessageHandler;
use Sofascore\PurgatoryBundle\Purger\PurgerInterface;
use Sofascore\PurgatoryBundle\Purger\SymfonyPurger;
use Sofascore\PurgatoryBundle\Purger\VarnishPurger;
use Sofascore\PurgatoryBundle\Purger\VoidPurger;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\CompoundValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\DynamicValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\EnumValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\ExpressionValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\PropertyValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\RawValuesResolver;
use Sofascore\PurgatoryBundle\RouteProvider\AbstractEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\CreatedEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\ExpressionLanguage\ExpressionLanguageProvider;
use Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess\PurgatoryPropertyAccessor;
use Sofascore\PurgatoryBundle\RouteProvider\RemovedEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\UpdatedEntityRouteProvider;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\PropertyAccess\PropertyAccessorBuilder;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->defaults()
            ->private()

        ->set('sofascore.purgatory.route_metadata_provider.attribute', AttributeMetadataProvider::class)
            ->tag('purgatory.route_metadata_provider')
            ->args([
                service('router'),
                [],
                [],
            ])

        ->set('sofascore.purgatory.route_metadata_provider.yaml', YamlMetadataProvider::class)
            ->tag('purgatory.route_metadata_provider')
            ->args([
                service('router'),
                [],
            ])

        ->set('sofascore.purgatory.target_resolver.for_properties', ForPropertiesResolver::class)
            ->tag('purgatory.target_resolver')

        ->set('sofascore.purgatory.target_resolver.for_groups', ForGroupsResolver::class)
            ->tag('purgatory.target_resolver')
            ->args([
                service('property_info.serializer_extractor')->nullOnInvalid(),
            ])

        ->set('sofascore.purgatory.target_resolver.for_response_groups', ForResponseGroupsResolver::class)
            ->tag('purgatory.target_resolver')
            ->args([
                service('sofascore.purgatory.target_resolver.for_groups'),
            ])

        ->set('sofascore.purgatory.purge_subscription_provider', PurgeSubscriptionProvider::class)
            ->args([
                tagged_iterator('purgatory.subscription_resolver'),
                tagged_iterator('purgatory.route_metadata_provider'),
                service('doctrine'),
                tagged_locator('purgatory.target_resolver', indexAttribute: 'for'),
                service('sofascore.purgatory.expression_language')->nullOnInvalid(),
            ])

        ->set('sofascore.purgatory.subscription_resolver.property', PropertyResolver::class)
            ->tag('purgatory.subscription_resolver')
            ->args([
                service('doctrine'),
            ])

        ->set('sofascore.purgatory.subscription_resolver.method', MethodResolver::class)
            ->tag('purgatory.subscription_resolver')
            ->args([
                tagged_iterator('purgatory.subscription_resolver'),
                service('property_info.reflection_extractor'),
            ])

        ->set('sofascore.purgatory.subscription_resolver.association', AssociationResolver::class)
            ->tag('purgatory.subscription_resolver')
            ->args([
                tagged_locator('purgatory.inverse_values_builder', indexAttribute: 'for'),
                service('property_info.reflection_extractor'),
                service('sofascore.purgatory.inverse_relation_expression_transformer'),
            ])

        ->set('sofascore.purgatory.subscription_resolver.embeddable', EmbeddableResolver::class)
            ->tag('purgatory.subscription_resolver')
            ->args([
                service('doctrine'),
            ])

        ->set('sofascore.purgatory.inverse_relation_expression_transformer', InverseRelationExpressionTransformer::class)
            ->args([
                service('property_info.reflection_extractor'),
            ])

        ->set('sofascore.purgatory.inverse_values_builder.compound', CompoundInverseValuesBuilder::class)
            ->tag('purgatory.inverse_values_builder')
            ->args([
                tagged_locator('purgatory.inverse_values_builder', indexAttribute: 'for'),
            ])

        ->set('sofascore.purgatory.inverse_values_builder.dynamic', DynamicInverseValuesBuilder::class)
            ->tag('purgatory.inverse_values_builder')

        ->set('sofascore.purgatory.inverse_values_builder.expression', ExpressionInverseValuesBuilder::class)
            ->tag('purgatory.inverse_values_builder')
            ->args([
                service('sofascore.purgatory.inverse_relation_expression_transformer'),
            ])

        ->set('sofascore.purgatory.inverse_values_builder.property', PropertyInverseValuesBuilder::class)
            ->tag('purgatory.inverse_values_builder')

        ->set('sofascore.purgatory.configuration_loader', ConfigurationLoader::class)
            ->args([
                service('sofascore.purgatory.purge_subscription_provider'),
            ])

        ->set('sofascore.purgatory.cached_configuration_loader', CachedConfigurationLoader::class)
            ->tag('kernel.cache_warmer')
            ->decorate('sofascore.purgatory.configuration_loader')
            ->args([
                service('.inner'),
                service('router'),
                '%kernel.build_dir%',
                '%kernel.debug%',
            ])

        ->set('sofascore.purgatory.doctrine_middleware', Middleware::class)
            ->args([
                service('sofascore.purgatory.entity_change_listener'),
            ])

        ->set('sofascore.purgatory.cache.expression_language')
            ->parent('cache.system')
            ->private()
            ->tag('cache.pool')

        ->set('sofascore.purgatory.expression_language_provider', ExpressionLanguageProvider::class)
            ->tag('purgatory.expression_language_provider')
            ->args([
                abstract_arg('Expression lang function locator'),
            ])

        ->set('sofascore.purgatory.expression_language', ExpressionLanguage::class)
            ->args([
                service('sofascore.purgatory.cache.expression_language')->nullOnInvalid(),
            ])

        ->set('sofascore.purgatory.route_provider.abstract', AbstractEntityRouteProvider::class)
            ->abstract()
            ->args([
                service('sofascore.purgatory.configuration_loader'),
                service('sofascore.purgatory.expression_language')->nullOnInvalid(),
                tagged_locator('purgatory.route_param_value_resolver', indexAttribute: 'for'),
                service('sofascore.purgatory.property_accessor'),
            ])

        ->set('sofascore.purgatory.route_provider.created_entity', CreatedEntityRouteProvider::class)
            ->parent('sofascore.purgatory.route_provider.abstract')
            ->tag('purgatory.route_provider')

        ->set('sofascore.purgatory.route_provider.removed_entity', RemovedEntityRouteProvider::class)
            ->parent('sofascore.purgatory.route_provider.abstract')
            ->tag('purgatory.route_provider')
            ->arg(4, service('doctrine'))

        ->set('sofascore.purgatory.route_provider.updated_entity', UpdatedEntityRouteProvider::class)
            ->parent('sofascore.purgatory.route_provider.abstract')
            ->tag('purgatory.route_provider')

        ->set('sofascore.purgatory.entity_change_purge_switcher', EntityChangePurgeSwitcher::class)
            ->tag('kernel.reset', ['method' => 'reset'])
        ->alias(EntityChangePurgeSwitcherInterface::class, 'sofascore.purgatory.entity_change_purge_switcher')

        ->set('sofascore.purgatory.entity_change_listener', EntityChangeListener::class)
            ->args([
                tagged_iterator('purgatory.route_provider'),
                service('router'),
                service('sofascore.purgatory.purger'),
                service('sofascore.purgatory.entity_change_purge_switcher'),
            ])
            ->tag('kernel.reset', ['method' => 'reset'])

        ->set('sofascore.purgatory.purger.void', VoidPurger::class)
            ->tag('purgatory.purger', ['alias' => 'void'])

        ->alias('sofascore.purgatory.purger', 'sofascore.purgatory.purger.void')
        ->alias(PurgerInterface::class, 'sofascore.purgatory.purger')

        ->set('sofascore.purgatory.purger.in_memory', InMemoryPurger::class)
            ->tag('purgatory.purger', ['alias' => 'in-memory'])

        ->set('sofascore.purgatory.purger.symfony', SymfonyPurger::class)
            ->tag('purgatory.purger', ['alias' => 'symfony'])
            ->args([
                service('http_cache.store'),
            ])

        ->set('sofascore.purgatory.purger.varnish', VarnishPurger::class)
            ->tag('purgatory.purger', ['alias' => 'varnish'])
            ->args([
                service('http_client'),
                param('.sofascore.purgatory.purger.hosts'),
            ])

        ->set('sofascore.purgatory.purger.async', AsyncPurger::class)
            ->decorate('sofascore.purgatory.purger', 'sofascore.purgatory.purger.sync')
            ->args([
                service('messenger.default_bus'),
            ])

        ->set('sofascore.purgatory.purge_message_handler', PurgeMessageHandler::class)
            ->args([
                service('sofascore.purgatory.purger.sync'),
            ])

        ->set('sofascore.purgatory.route_param_value_resolver.compound', CompoundValuesResolver::class)
            ->tag('purgatory.route_param_value_resolver')
            ->args([
                tagged_locator('purgatory.route_param_value_resolver', indexAttribute: 'for'),
            ])

        ->set('sofascore.purgatory.route_param_value_resolver.enum', EnumValuesResolver::class)
            ->tag('purgatory.route_param_value_resolver')

        ->set('sofascore.purgatory.route_param_value_resolver.property', PropertyValuesResolver::class)
            ->tag('purgatory.route_param_value_resolver')
            ->args([
                service('sofascore.purgatory.property_accessor'),
            ])

        ->set('sofascore.purgatory.route_param_value_resolver.raw', RawValuesResolver::class)
            ->tag('purgatory.route_param_value_resolver')

        ->set('sofascore.purgatory.route_parameter_resolver.dynamic', DynamicValuesResolver::class)
            ->tag('purgatory.route_param_value_resolver')
            ->args([
                abstract_arg('Route param service locator'),
                service('sofascore.purgatory.property_accessor'),
            ])

        ->set('sofascore.purgatory.route_parameter_resolver.expression', ExpressionValuesResolver::class)
            ->tag('purgatory.route_param_value_resolver')
            ->args([
                service('sofascore.purgatory.expression_language')->nullOnInvalid(),
            ])

        ->set('sofascore.purgatory.property_accessor', PurgatoryPropertyAccessor::class)
            ->args([
                service('property_accessor'),
            ])

        ->set('sofascore.purgatory.context_formatter', ContextFormatter::class)

        ->set('sofascore.purgatory.command.purge_on_debug', DebugCommand::class)
            ->args([
                service('sofascore.purgatory.configuration_loader'),
                service('doctrine'),
                service('debug.file_link_formatter')->nullOnInvalid(),
                param('kernel.project_dir'),
                service('sofascore.purgatory.context_formatter'),
            ])
            ->tag('console.command')
    ;

    // @TODO Make unconditional when Symfony <8.2 support is dropped
    if (method_exists(PropertyAccessorBuilder::class, 'enableWildcardReads')) {
        $container->services()
            ->set('sofascore.purgatory.symfony_property_accessor')
                ->parent('property_accessor')
                // Named, as the "property_accessor" service of FrameworkBundle <8.2 has only five arguments
                ->arg('$wildcardReads', true)

            ->get('sofascore.purgatory.property_accessor')
                ->args([
                    service('sofascore.purgatory.symfony_property_accessor'),
                ])
        ;
    }
};
