# Taphra (bundled copy)

ScourJet runs on Taphra, a small PHP framework. This directory is a copy of the Taphra files ScourJet needs at run time:
the core (`taphra/`), its packages (`packages/`) and the application skeleton (`app/`). It is installed through
Composer path repositories in ScourJet's `composer.json`, so `composer install` needs nothing outside this repository.

Taphra is released under the MIT License (see [LICENSE](LICENSE)). The rest of ScourJet has its own licences: see
[LICENSING.md](../../LICENSING.md) at the root of the repository.

Taphra is not yet published as its own package. Until it is, change Taphra here, in this copy, and run
`composer install` again: the packages are copied into `vendor/`, not linked.
