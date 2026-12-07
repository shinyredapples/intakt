## PHP 8.5 in use

- `Uri\Rfc3986\Uri` for the `Origin` of a dashboard write, compared with the address the request names, so a page on another site cannot act behind a reverse proxy: `src/Core/Dashboard/Infrastructure/DashboardHost.php` (in progress, #4531, part 1 of #4489).
