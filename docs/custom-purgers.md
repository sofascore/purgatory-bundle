# Custom Purgers

You can create custom purgers by implementing the [`PurgerInterface`][0]. This allows you to define your own logic for
handling purge requests. Once implemented, be sure to tag your custom purger with `purgatory.purger` to make it
available for configuration.

Here's an example of a custom purger for Cloudflare:

```php
use Sofascore\PurgatoryBundle\Purger\PurgerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('purgatory.purger', ['alias' => 'cloudflare'])]
class CloudflarePurger implements PurgerInterface
{
    public function purge(iterable $purgeRequests): void
    {
        // Your custom logic to send purge requests to Cloudflare
    }
}
```

## Enabling Your Custom Purger

To enable your custom purger, update your configuration file with the alias you specified:

```yaml
# config/packages/purgatory.yaml
purgatory:
    purger: cloudflare
```

In this example, the alias `cloudflare` is used to refer to the custom purger.

## Passing Context to Your Purger

A purge subscription can carry a `context`, an array the bundle hands to your purger untouched. Use it to tell the
purger how to process the purges a subscription triggers, for example to throttle purges caused by comments but not
by post edits:

```php
#[Route('/post/{id}', 'post_details')]
#[PurgeOn(Post::class)]
#[PurgeOn(Comment::class, routeParams: ['id' => 'post.id'], context: ['throttle' => 8])]
public function detailsAction(Post $post)
{
}
```

Each `PurgeRequest` has a `contexts` list with the context of every subscription that led to its URL. A URL is
purged only once per flush, so when a post is edited and commented on in the same flush, the request above carries
both `[]` and `['throttle' => 8]`. An empty array stands for a subscription without context:

```php
public function purge(iterable $purgeRequests): void
{
    foreach ($purgeRequests as $purgeRequest) {
        // Hold the purge back only if every subscription behind the URL asked for it
        $throttle = min(array_map(
            static fn (array $context): int => $context['throttle'] ?? 0,
            $purgeRequest->contexts,
        ));

        // ...
    }
}
```

Read `$purgeRequest->contexts` rather than `$purgeRequest->route->context`. When several subscriptions lead to the
same URL, the request keeps the route of the first one, so its context is only one of them.

The context ends up in the cached configuration, so it may only contain scalars, enums, nulls and arrays. `INF` and
`NAN` aren't allowed either.

When purges are processed asynchronously, the context travels in the Messenger message. With the Symfony serializer
(`messenger.transport.symfony_serializer`), enums don't reach the purger as enum cases. To support any serializer, put
the enum's value in the context and turn it back into a case in the purger, for example with
`Priority::from($context['priority'])`.

### Sharing Context Across a Controller

To give every subscription of a controller or of an action the same context, add the [`#[PurgeContext]`][1] attribute to
the controller class or to the action. It accepts the same values as the `context` parameter of `#[PurgeOn]`:

```php
use Sofascore\PurgatoryBundle\Attribute\PurgeContext;
use Sofascore\PurgatoryBundle\Attribute\PurgeOn;

#[PurgeContext(['priority' => 'low', 'varnish' => ['tags' => ['social'], 'ttl' => 60]])]
class SocialController
{
    #[Route('/social/feed', 'social_feed')]
    #[PurgeOn(Post::class)]
    public function feedAction()
    {
    }

    #[Route('/social/post/{id}', 'social_post')]
    #[PurgeContext(['varnish' => ['tags' => ['social', 'post'], 'ttl' => 5]])]
    #[PurgeOn(Post::class)]
    #[PurgeOn(Comment::class, routeParams: ['id' => 'post.id'], context: ['priority' => 'high'])]
    public function postAction(Post $post)
    {
    }

    #[Route('/social/live', 'social_live')]
    #[PurgeContext(['varnish' => null])]
    #[PurgeOn(Post::class)]
    public function liveAction()
    {
    }
}
```

The context of a subscription starts as the context of the class. The context of the action replaces the top-level keys
it sets, and then the `context` parameter of `#[PurgeOn]` does the same. A value replaces the previous one as a whole,
without merging nested arrays, so `postAction()` repeats the `social` tag to keep it. To clear a value, set it to
`null`, as `liveAction()` does.

In this example, the purger receives these contexts:

| Route         | Entity    | Context                                                                           |
|---------------|-----------|-----------------------------------------------------------------------------------|
| `social_feed` | `Post`    | `['priority' => 'low', 'varnish' => ['tags' => ['social'], 'ttl' => 60]]`         |
| `social_post` | `Post`    | `['priority' => 'low', 'varnish' => ['tags' => ['social', 'post'], 'ttl' => 5]]`  |
| `social_post` | `Comment` | `['priority' => 'high', 'varnish' => ['tags' => ['social', 'post'], 'ttl' => 5]]` |
| `social_live` | `Post`    | `['priority' => 'low', 'varnish' => null]`                                        |

The context of an action also applies to the `#[PurgeOn]` attributes of its controller class, and the order of the
attributes doesn't matter. The `#[PurgeContext]` attribute isn't available in the YAML configuration.

A controller class or action can have only one context attribute, `#[PurgeContext]` or one of your own described below,
otherwise an exception is thrown during cache warmup.

#### Creating Your Own Context Attribute

You can create your own context attributes by extending `PurgeContext`. Your attribute needs its own `#[\Attribute]`
declaration and has to call the parent constructor:

```php
use Sofascore\PurgatoryBundle\Attribute\PurgeContext;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class PurgePriority extends PurgeContext
{
    public function __construct(Priority $priority)
    {
        parent::__construct(['priority' => $priority->value]);
    }
}
```

You can then use `#[PurgePriority(Priority::High)]` on a controller class or action. The `context` parameter of
`#[PurgeOn]` accepts any `PurgeContext` too, so `#[PurgeOn(Comment::class, context: new PurgePriority(Priority::High))]`
works as well.

## Finding the Source of a Purge

Each `PurgeRequest` has a `sources` list with a [`PurgeSource`][2] for every change that led to its URL. A source has
the `class` of the changed object, the `action` and the changed `properties` that caused the purge, in alphabetical
order. Use it, for example, to log which changes cause the most purges:

```php
use Sofascore\PurgatoryBundle\Purger\PurgeSource;

public function purge(iterable $purgeRequests): void
{
    foreach ($purgeRequests as $purgeRequest) {
        $sources = array_map(
            static fn (PurgeSource $source): string => sprintf(
                '%s:%s[%s]',
                $source->class,
                $source->action->value,
                implode(',', $source->properties),
            ),
            $purgeRequest->sources,
        );

        // For example ['App\Entity\Post:update[title]', 'App\Entity\Comment:create[author,post,text]']
        $this->logger->info('Purging {url}', ['url' => $purgeRequest->url, 'sources' => $sources]);

        // ...
    }
}
```

The properties of a source are the changed properties that the subscription targets. A subscription without a target,
such as `#[PurgeOn(Comment::class)]`, watches the whole object, so its sources list every changed property. The same is
true for a target that is a relation, such as `target: 'comments'`, when one of the related objects changes.

The changed properties come from the change set of Doctrine. A created object counts every property it is inserted
with, which includes its identifier when the identifier comes from a sequence, but not when an identity column
generates it. A removed object has no changed properties, unless it's an orphan removed by `orphanRemoval`.

When a post is edited and commented on in the same flush, the request for the post's URL carries both sources. A change
that leads to the same URL through several subscriptions has a source for each set of properties they target. Changes
of several objects of the same class, with the same action and properties, count as one source.

The list is empty when the purge request doesn't come from a change, for example when your own code creates it. For
the routes of a [custom route provider](custom-route-providers.md), a source lists every changed property, unless the
provider passes the properties that led to a route.

[0]: https://github.com/sofascore/purgatory-bundle/blob/2.x/src/Purger/PurgerInterface.php
[1]: https://github.com/sofascore/purgatory-bundle/blob/2.x/src/Attribute/PurgeContext.php
[2]: https://github.com/sofascore/purgatory-bundle/blob/2.x/src/Purger/PurgeSource.php
