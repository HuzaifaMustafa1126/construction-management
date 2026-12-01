# Drawer acceptance launcher

This Windows/XAMPP launcher uses the existing disposable MariaDB schema. The CLI runs preflight only. HTTP also defaults to preflight only and returns an empty 204 after checking the actual worker. Detailed diagnostics go to local stderr. Rejections return a generic 503.

Create these directories beneath the ignored `runtime` directory beside `launch.php`:

- `storage/app/private`
- `storage/framework/views`
- `upload-tmp`
- `cache`
- `www`, an empty HTTP document root

Configure `runtime/.env.drawer_acceptance` with a dedicated Laravel app key, the local MariaDB connection at `127.0.0.1:3306`, the database `construction_drawer_acceptance`, and the authorized local credentials. Leave `DB_URL` empty. Use array cache and sessions, array mail, and synchronous queues. Keep the application debug flag off. The launcher selects `drawer_acceptance` explicitly.

From the repo root in PowerShell:

```powershell
$runtime = (Resolve-Path tools/drawer-acceptance/runtime).Path
$launcher = (Resolve-Path tools/drawer-acceptance/launch.php).Path
$php = 'C:/xampp/php/php.exe'
Remove-Item Env:DRAWER_ACCEPTANCE_SERVE -ErrorAction SilentlyContinue
& $php -d "upload_tmp_dir=$runtime/upload-tmp" $launcher
& $php -d display_errors=0 -d "upload_tmp_dir=$runtime/upload-tmp" `
  -S 127.0.0.1:8017 -t "$runtime/www" $launcher
```

Verify CLI success before starting HTTP. Request `http://127.0.0.1:8017/` from a separate shell and confirm the empty 204 and the worker’s local preflight output. The PHP start command fixes the upload staging directory before request bodies can be parsed.

For a separately authorized acceptance run, setting `DRAWER_ACCEPTANCE_SERVE=1` before starting HTTP forwards requests to Laravel only after preflight. Keep the listener bound to loopback. The launcher rejects cached Laravel configuration and directs other bootstrap caches into the disposable runtime directory.
