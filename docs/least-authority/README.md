## Introduction
The project at scope extends the Nextcloud App "Collectives". Collectives lets Nextcloud users collect and manage shared knowledge in a markdown wiki like e.g. Notion. Our addition will enable users to easily generate static HTML out of a selectable set of collective (markdown) pages and have the static HTML site served under a custom slug and in the future also subdomain.

* [Introduction - Nextcloud Collectives + Publish Service in a nutshell](nutshell.md)
* [Architecture - Isolation vs Simplicity](architecture-options.md)
* [Assets](assets.md)
* [Threat model: build process](threat-model-build-process.md)
* [Threat model: deployed pages](threat-model-deployed-pages.md)
* [Threats and measures](threats-and-measures.md)

## What do we want to discuss?
* Authentication
  1. How good is our [current authentication model](architecture-options.md#authentication)?

* Hosting
  1. Can the [delivery of deployed HTML](threat-model-deployed-pages.md) in its current implementation be considered safe (enough)?
  2. How to communicate [potentially dangerous configurations](threat-model-deployed-pages.md#deliver-content-under-same-subdomain) to admins?

## Our goal with this consulting
* **Finalize Architecture:** We need to finalize our architecture before our first release. Here we are in a difficult situation:
Our admin target audience wants/needs a simple service which is maintainable and easy to understand.
On the other side, we ask ourselves [how much isolation](architecture-options.md#compared) we need during building HTML based on user input we don't know
to provide a reasonably secure service.
* **Widen our Security Perspective**: Learn about dangers/problems we don't see yet from our dev perspective


## Project Structure
The project is made up of several repos containing code and documentation for each of the services / components described above

* Our [feature branch](https://github.com/nextcloud/collectives/pull/2769) at [Nextcloud collectives](https://github.com/nextcloud/collectives)
* [Publish API service](https://github.com/nextcloud-publish/publish) ([API reference](https://nextcloud-publish.github.io/publish/))
* [Publish worker service](https://github.com/nextcloud-publish/publish-worker)
* [SSG library](https://github.com/nextcloud-publish/ssg-library) ([security model](https://github.com/nextcloud-publish/ssg-library#security-model))
