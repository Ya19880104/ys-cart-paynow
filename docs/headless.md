# PayNow Headless Integration

## Shipping method IDs

Use these IDs when rendering or submitting shipping choices:

```text
ys_ec_paynow_ship_711
ys_ec_paynow_ship_family
ys_ec_paynow_ship_hilife
ys_ec_paynow_ship_tcat
```

## Store selection

For convenience-store methods, request a PayNow store-map URL:

```text
POST /wp-json/ys-ecommerce-headless/v1/stores/paynow/map-url
```

Expected payload:

```json
{
  "shipping_id": "ys_ec_paynow_ship_711",
  "return_url": "https://example.com/checkout"
}
```

The returned map_url opens a short-lived local form bridge. Open it unchanged; the bridge posts the PayNow reference fields to the selected production/test environment. Do not turn it into a GET request to the PayNow map. PayNow posts selected store data back to:

```text
/wp-json/ys-ecommerce/v1/paynow/store-callback
```

## Security notes

- Validate shipping method IDs against the YS CART checkout response.
- Use `shipping_id` as the public payload key. PayNow's route reads that key
  directly before checking provider and method state.
- Keep the PayNow API password and shipping-status callback token on the server.
- The map form contains only the reference protocol encrypted API code, never the plaintext password.
- Treat callback payloads as untrusted until provider validation succeeds.
