# YS CART PayNow Headless Integration Guide

Use this when integrating PayNow logistics with a headless YS CART storefront.

- Use YS CART shipping method IDs beginning with `ys_ec_paynow_ship_`.
- For CVS methods, request `/stores/paynow/map-url` before redirecting customers to store selection.
- Send the selected method as `shipping_id`; do not use `shipping_method` for
  PayNow map requests.
- Treat `/paynow/store-callback` as a provider callback route, not a browser UI
  API.
- Keep the PayNow API password and private status-callback token on the server.
- Open the returned map_url unchanged; its local form bridge submits PayNow map fields by POST.
- Keep PayNow runtime source outside YS CART core.
- Verify the plugin is installed and active through YS Hub Installer before debugging shipping registration.
