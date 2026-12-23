---
id: symfony-bundle
title: Symfony bundle
sidebar_label: Symfony bundle
---

The [GraphQLite bundle](https://github.com/thecodingmachine/graphqlite-bundle) integrates GraphQLite into Symfony
applications. Its documentation is maintained in the bundle's own repository, next to the code it describes:

**[Read the Symfony bundle documentation](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/README.md)**

The Symfony pages that used to be part of this documentation have moved there:

- [Installation](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/installation.md), with or
  without Symfony Flex, followed by a [getting started tutorial](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/getting-started.md)
- [Configuration reference](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/configuration.md),
  including the `debug` flags that control error handling
- [Security](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/security.md): the `login` and
  `logout` mutations, the `me` query, introspection and the query complexity and depth limits
- [The Request and the GraphQL context](https://github.com/thecodingmachine/graphqlite-bundle/blob/master/docs/request-context.md),
  for injecting the Symfony `Request`

Everything that is not specific to Symfony (queries, mutations, types, input types, pagination, error handling and so
on) is described in the rest of this documentation and works the same way with the bundle.
