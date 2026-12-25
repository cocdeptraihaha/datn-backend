# Backend static type analysis

With the development PHPStan/Larastan dependencies provisioned, run:

    php vendor/bin/phpstan analyse --configuration=phpstan-typed.neon --memory-limit=1G

This standalone level-5 configuration retains Larastan and Carbon extensions; it does not ignore diagnostics or lower rule levels. The Stancl stub describes the installed package's tenant-specific Eloquent collection and its inherited model factory: TenantCollection contains the model supplied by the Eloquent query, and newCollection() creates a collection for that same tenant model. No vendor or runtime implementation is altered. Review the stub when upgrading Stancl tenancy.

In environments without these development dependencies, provision the team's chosen versions before using this analyzer.
