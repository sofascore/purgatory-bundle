# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres
to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.4.0] - 2026-12-16

### Added

- Support `[*]` anywhere in a property path on Symfony 8.2+, such as followed by an index in `items[*][id]`, and `[\*]`
  for a literal `*` index by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/187
- `sources` on purge requests to tell purgers which changes led to a purge, with the class, the action and the changed
  properties that caused it. Custom route providers can pass these properties to `PurgeRoute` by @petarf-sofascore
  in https://github.com/sofascore/purgatory-bundle/pull/189

## [2.3.0] - 2026-12-02

### Added

- `#[PurgeContext]` attribute to set a `context` for every purge subscription of a controller or an action, where the
  top-level keys of the action context, and then of the `#[PurgeOn]` context, take precedence. It can be extended to
  create your own context attributes, and the `context` option of `#[PurgeOn]` also accepts it. Custom subscription
  resolvers should pass `RouteMetadata::$context` to the purge subscriptions they create by @petarf-sofascore
  in https://github.com/sofascore/purgatory-bundle/pull/182
- Add a JSON schema for YAML purge subscriptions, for autocompletion and validation in IDEs and with `lint:yaml`
  by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/184

### Changed

- Compile the `if` expressions of `#[PurgeOn]` attributes when warming up the cache on Symfony 8.2 and later, so they
  are evaluated without being parsed, except in the inverse subscriptions of `OneTo*` relations by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/188

## [2.2.0] - 2026-11-16

### Changed

- Resolve the route parameters of a subscription once per entity change instead of once for every changed property it
  targets by @lskupnjak in https://github.com/sofascore/purgatory-bundle/pull/180

## [2.1.0] - 2026-11-11

### Added

- `context` option on purge subscriptions to tell purgers how to process the purges they trigger by @petarf-sofascore
  in https://github.com/sofascore/purgatory-bundle/pull/176

## [2.0.3] - 2026-11-10

### Fixed

- Fix manually tagged route parameter services and Expression Language functions requiring a `method` attribute and only
  failing at runtime when the method doesn't exist by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/178
- Fix an invalid value in a YAML purge subscription, such as an unknown `actions` value, throwing a bare `ValueError`
  that doesn't name the route by @petarf-sofascore in https://github.com/sofascore/purgatory-bundle/pull/179

## [2.0.2] - 2026-10-09

### Fixed

- Fix `VarnishPurger` not reporting transport errors with `PurgeRequestFailedException` by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/173
- Fix `AsyncPurger` dispatching an empty message for empty iterables by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/174
- Fix `TraceablePurger` dropping purge requests with duplicate keys by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/175

## [2.0.1] - 2026-09-29

### Fixed

- Fix installation alongside `symfony/polyfill-deepclone`, the DeepClone extension version is now checked at runtime
  instead of through a Composer conflict by @Brajk19 in https://github.com/sofascore/purgatory-bundle/pull/172

## [2.0.0] - 2026-09-29

### Added

- `ExpressionValues` to enable resolution of route parameter values via expressions by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/112
- Ability to pass a static method callable as a `DynamicValues` provider by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/137
- Ability to use a closure as the `if` condition of `#[PurgeOn]` on PHP 8.5+ by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/116
- Ability to use a static method callable as the `if` condition of `#[PurgeOn]` by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/163
- Ability to pass a closure as a `DynamicValues` provider on PHP 8.5+ by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/163
- Ability to control whether entity changes trigger purge requests with the `purge_on_entity_change` option and the
  `EntityChangePurgeSwitcher` by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/166
- `test` option, which enables a `TestEntityChangePurgeSwitcher` whose state can be overridden globally by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/155
- PHPUnit extension to enable purging on entity changes only for tests marked with the `#[WithEntityChangePurging]`
  attribute by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/155

### Changed

- Method `AbstractValues::toArray()` is now `final` by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/130
- Method `AbstractValues::getValues()` is now `protected` by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/130
- `CompoundValues` no longer extends `AbstractValues` by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/130
- Rename first constructor argument in `DynamicValues` to `$provider` by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/137
- Rename second constructor argument in `DynamicValues` to `$propertyPath` by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/130
- Rename `PropertyNotAccessibleException` to `AccessorNotInferableException` by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/issues/156
- Mark `CreatedEntityRouteProvider`, `UpdatedEntityRouteProvider` and `RemovedEntityRouteProvider` as `@internal` by
  @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/157
- Constructors of `DynamicValuesResolver` and `PropertyValuesResolver` now require a `PurgatoryPropertyAccessor`
  instead of a `PropertyAccessorInterface` by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/158
- Constructor of `AssociationResolver` now requires an inverse values builder locator, a
  `PropertyReadInfoExtractorInterface` and an `InverseRelationExpressionTransformer` by @HypeMC and @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/123, https://github.com/sofascore/purgatory-bundle/pull/112
  and https://github.com/sofascore/purgatory-bundle/pull/116
- `PropertyNotAccessibleException` is now thrown when a property path cannot be read, with the original property
  accessor exception as the previous exception by @klezaic in https://github.com/sofascore/purgatory-bundle/pull/110
- `EntityChangeListener` now implements `ResetInterface` and clears queued purge requests on `kernel.reset` by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/167
- Constructor of `EntityChangeListener` now requires an `EntityChangePurgeSwitcher` by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/166
- Move compiler passes to the `Sofascore\PurgatoryBundle\DependencyInjection` namespace and add the `CompilerPass`
  suffix to their names by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/151

### Removed

- Symfony v5 support by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/128
- Symfony v8.0 support by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/153
- `InverseValuesAwareInterface`, use dedicated builder services instead by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/123
- `ValuesInterface::getValues()`, use public properties instead by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/130
- `ValueNotIterableException`, `PropertyNotAccessibleException` is thrown instead by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/110
- `PurgatoryExtension` and `Configuration` from the `DependencyInjection` namespace, the bundle now extends
  `AbstractBundle` by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/151

## [1.7.0] - 2026-11-16

### Changed

- Resolve the route parameters of a subscription once per entity change instead of once for every changed property it
  targets by @lskupnjak in https://github.com/sofascore/purgatory-bundle/pull/180

## [1.6.2] - 2026-11-10

### Fixed

- Fix manually tagged route parameter services and Expression Language functions requiring a `method` attribute and only
  failing at runtime when the method doesn't exist by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/178
- Fix an invalid value in a YAML purge subscription, such as an unknown `actions` value, throwing a bare `ValueError`
  that doesn't name the route by @petarf-sofascore in https://github.com/sofascore/purgatory-bundle/pull/179

## [1.6.1] - 2026-10-09

### Fixed

- Fix `VarnishPurger` not reporting transport errors with `PurgeRequestFailedException` by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/173
- Fix `AsyncPurger` dispatching an empty message for empty iterables by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/174
- Fix `TraceablePurger` dropping purge requests with duplicate keys by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/175

## [1.6.0] - 2026-09-21

### Added

- Add the `ForResponseGroups` target which resolves properties from the serialization groups of the `#[Serialize]`
  attribute by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/154

## [1.5.0] - 2026-08-25

### Changed

- Replace usage of deprecated `defaultIndexMethod` with `indexAttribute` and a compiler pass by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/152

## [1.4.0] - 2026-07-22

### Added

- Use `.kernel.config_dir` as default mapping path when available by @klezaic
  in https://github.com/sofascore/purgatory-bundle/pull/149

## [1.3.2] - 2026-06-10

### Fixed

- Fix purge route generation when Doctrine change sets contain a `PersistentCollection` by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/144

## [1.3.1] - 2026-06-08

### Fixed

- Fix nullsafe operator usage with collection property accessors by @Brajk19
  in https://github.com/sofascore/purgatory-bundle/pull/140

## [1.3.0] - 2025-12-15

### Added

- Allow Symfony v8 in `composer.json` by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/119

## [1.2.1] - 2025-10-13

### Added

- Allow Doctrine bundle v3 in `composer.json` by @HypeMC in https://github.com/sofascore/purgatory-bundle/pull/114

## [1.2.0] - 2025-04-28

### Added

- Validate `if` expression during cache warmup by @Brajk19 in https://github.com/sofascore/purgatory-bundle/pull/101
- Throw when `if` expression returns non-boolean by @Brajk19 in https://github.com/sofascore/purgatory-bundle/pull/105

## [1.1.1] - 2025-04-14

### Fixed

- Fix `if` with nullable inverse subscriptions by @Brajk19 in https://github.com/sofascore/purgatory-bundle/pull/98
  and https://github.com/sofascore/purgatory-bundle/pull/99

## [1.1.0] - 2025-01-27

### Added

- Validate route params during compilation by @Brajk19 in https://github.com/sofascore/purgatory-bundle/pull/90

## [1.0.1] - 2024-10-28

### Fixed

- Fix error when the Serializer component is not installed by @HypeMC
  in https://github.com/sofascore/purgatory-bundle/pull/72

## [1.0.0] - 2024-10-25

- Initial release

[2.4.0]: https://github.com/sofascore/purgatory-bundle/compare/v2.3.0...v2.4.0
[2.3.0]: https://github.com/sofascore/purgatory-bundle/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/sofascore/purgatory-bundle/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/sofascore/purgatory-bundle/compare/v2.0.3...v2.1.0
[2.0.3]: https://github.com/sofascore/purgatory-bundle/compare/v2.0.2...v2.0.3
[2.0.2]: https://github.com/sofascore/purgatory-bundle/compare/v2.0.1...v2.0.2
[2.0.1]: https://github.com/sofascore/purgatory-bundle/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.6.0...v2.0.0
[1.7.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.6.2...v1.7.0
[1.6.2]: https://github.com/sofascore/purgatory-bundle/compare/v1.6.1...v1.6.2
[1.6.1]: https://github.com/sofascore/purgatory-bundle/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.3.2...v1.4.0
[1.3.2]: https://github.com/sofascore/purgatory-bundle/compare/v1.3.1...v1.3.2
[1.3.1]: https://github.com/sofascore/purgatory-bundle/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/sofascore/purgatory-bundle/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.1.1...v1.2.0
[1.1.1]: https://github.com/sofascore/purgatory-bundle/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/sofascore/purgatory-bundle/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/sofascore/purgatory-bundle/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/sofascore/purgatory-bundle/releases/tag/v1.0.0
