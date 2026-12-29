# Error codes

| Code | Meaning | Where |
|---|---|---|
| `E-SCP-IND-001` | `?page=` of the industry locations address is not a positive number (HTTP 422) | `src/Http/Controllers/IndustryController.php` |
| `E-SCP-IND-002` | The time of a successful asset or industry job refresh could not be saved (log only) | `src/Services/IndustryRefreshes.php` |
