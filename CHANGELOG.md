# Changelog

## [1.1.13] - 2026-12-07

### Fixed

- Correct PayNow logistics credentials, production/test hosts, store-map POST, Triple DES encryption, PassCode, shipment creation, cancellation, inquiry and label printing to match the existing shipping integration.
- Receive shipping-status callbacks with a persistent site token, shipment binding, status CAS and durable replay protection. Keep callback routes available while logistics methods are disabled without changing orders.
- Show the two merchant callback URLs separately from headless API documentation, with accessible copy controls, credential notices and central admin form components.
- Preserve the store-selection return context and serve callback HTML and provider acknowledgements with their required content types.

## [1.1.12] - 2026-09-13

### Changed

- Upgrade the bundled YS Plugin Hub Client to 2.0.7 and replace its legacy
  Ajax admin controller with capability-checked REST routes.
- Raise the supported PHP minimum to 8.2 to match the bundled runtime.

## [1.1.11] - 2026-07-28

### Fixed

- Stop the bundled YS Hub Client library from registering an invalid
  WooCommerce HPOS declaration from its vendor path.
