# Email

Needed for password resets, notifications, reminders and the Crewmail. Without it AdamRMS works, but sends nothing.

*Server settings → Email*

## With your own mailbox (SMTP)

| Setting | Example |
|---|---|
| Email sending | Enabled |
| Email provider | SMTP |
| From email address | `rms@example.com` |
| SMTP server address | `smtp.example.com` |
| Username, password | Of the mailbox. Many providers need an app password |
| Port and encryption | `465` with SSL, or `587` with TLS |

Or in `.env`:

```sh
CONFIG_EMAILS_ENABLED=Enabled
CONFIG_EMAILS_PROVIDER=SMTP
CONFIG_EMAILS_FROMEMAIL=rms@example.com
CONFIG_EMAILS_SMTP_SERVER=smtp.example.com
CONFIG_EMAILS_SMTP_USERNAME=rms@example.com
CONFIG_EMAILS_SMTP_PASSWORD='your password'
CONFIG_EMAILS_SMTP_PORT=465
CONFIG_EMAILS_SMTP_ENCRYPTION=SSL
```

## With a service

Sendgrid, Mailgun, Postmark and Cloudflare need an API key. Mailgun also needs its region, Cloudflare your account ID. The sender's domain has to be verified with them.

## Before you switch it on

New users then have to confirm their address with a code. Test it first: request a password reset for your own account, and look into the spam folder too.

## Nothing arrives

- The *from* address usually has to belong to the mailbox or a verified domain.
- Many home connections and hosters block port 25. Use 465 or 587.
- `docker compose logs app` shows errors.
