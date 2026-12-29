# Troubleshooting

`docker compose logs app` shows what AdamRMS says about a problem. `docker compose ps` shows whether everything is running.

## Signing in

| Problem | Look at |
|---|---|
| The login page comes back again and again | [Root URL](../server/settings.md#general) must be exactly the address in the browser, including `https://`. Behind a proxy, `X-Forwarded-Proto` has to be [passed on](https.md) |
| Signed out all the time | Switch off *Lock sessions to IP address* |
| No email with a code or link | [Email](../server/email.md#nothing-arrives) |
| Signed in, but nothing there | You don't belong to a business yet: [Getting started](../getting-started.md#joining-a-business) |

## Pages and buttons

| Problem | Look at |
|---|---|
| A tab, menu entry or button is missing | The [module](../business/general.md#modules) is off, or your [role](../business/roles.md) doesn't allow it |
| Page looks broken after an update | Reload with `Ctrl`+`F5`. Behind Cloudflare, clear its cache |
| Page not found | You may be in another business: switch it in the menu |

## Scanning

| Problem | Look at |
|---|---|
| Camera not available | The page has to be opened over [https](https.md), and the browser needs permission for the camera |
| Handheld scanner types, but nothing happens | It has to send *Enter* after each code |
| Codes don't scan | Print at 100 %, and set the right dpi in the [label template](../assets/labels.md#designing) |

## Files

| Problem | Look at |
|---|---|
| Can't upload | [File storage](../server/files.md) is off, the business has reached its limit, or the file is larger than 64 MB. A proxy may have a smaller limit |
| Pictures don't show | With MinIO: its address has to be reachable from your browser, and be https if AdamRMS is |

## Something is wrong in AdamRMS

Report it on [GitHub](https://github.com/jogaxell/adam-rms/issues) with the version from the bottom of the page, what you did, and what happened. Leave out passwords, names and other personal data: everybody can read it.
