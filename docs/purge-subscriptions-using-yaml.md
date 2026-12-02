# Configure Purge Subscriptions Using YAML

Purge subscriptions can also be configured using YAML. This is particularly useful if you have routes without an
associated controller or action.

Each top-level key is the **route name** the subscription applies to. YAML files placed in `config/purgatory/` are
loaded automatically. To load definitions from other files or directories, list them under the `mapping_paths`
configuration option.

To get started, create a YAML file in `config/purgatory/`, for example:

```yaml
# config/purgatory/post.yaml

# Basic example
post_details:
    class: App\Entity\Post

# Explicit mapping of route parameters
post_details:
    class: App\Entity\Post
    route_params:
        postId: id

# Targeting specific properties
post_details:
    class: App\Entity\Post
    target: [ title, text ]

# Targeting specific methods
post_details:
    class: App\Entity\Post
    target: titleAndAuthor

# Using serialization groups
post_details:
    class: App\Entity\Post
    target: !for_groups [ common ]

# Adding conditional logic with Expression Language
post_details:
    class: App\Entity\Post
    if: 'obj.upvotes > 3000'

# Adding conditional logic with a static method
post_details:
    class: App\Entity\Post
    if: 'App\\MyClass::isPopular'

# Adding multiple purge subscriptions
post_details:
    - class: App\Entity\Post
      target: [ title, text ]
    - class: App\Entity\Author
      target: name

# Limiting by action type
post_details:
    class: App\Entity\Post
    actions: update

# Passing context to the purger
post_details:
    class: App\Entity\Comment
    route_params:
        postId: post.id
    context:
        throttle: 8

# Complex route parameters
posts_list:
    class: App\Entity\Post
    route_params:
        lang: !compound
            - !enum App\Enum\LanguageCodes
            - !raw XK

# Using values provided by an expression
posts_list_by_author:
    class: App\Entity\Author
    route_params:
        full_name: !expression 'obj.firstName~"-"~obj.lastName'

# Using values provided by a service
posts_list:
    class: App\Entity\Post
    route_params:
        type: !dynamic my_service

# Limiting the value passed to the service using a property path
posts_list:
    class: App\Entity\Post
    route_params:
        type: !dynamic [ my_service, prop ]

# Using values provided by a static method
posts_list:
    class: App\Entity\Post
    route_params:
        type: !dynamic 'App\\MyClass::getValue'

# Using values provided by a static method with a property path
posts_list:
    class: App\Entity\Post
    route_params:
        type: !dynamic [ 'App\\MyClass::getValue', prop ]
```

## Autocompletion and Validation

To get autocompletion and validation in your IDE, point the file to the JSON schema of purge subscriptions in a comment
at the top:

```yaml
# config/purgatory/post.yaml
# yaml-language-server: $schema=../../vendor/sofascore/purgatory-bundle/config/schema/purge-subscriptions.schema.json

post_details:
    class: App\Entity\Post
```

Since Symfony 8.2, the `lint:yaml` command also validates the file against this schema when `opis/json-schema` is
installed. Files that use tags such as `!for_groups` need the `--parse-tags` option:

```shell
bin/console lint:yaml config/purgatory --parse-tags
```
