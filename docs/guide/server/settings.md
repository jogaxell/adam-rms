# Server settings

*Server settings* apply to every business on the server. Only people with a [server role](users-and-businesses.md#server-roles) see them.

![Server settings](../images/server-settings.png)

Every setting can also be given in the `.env` file. Its name is shown below each field. A value from there wins, and the field is then locked. [`.env.example`](../../../.env.example) lists all of them. After changing `.env`, run `docker compose up -d`.

## General

- **Root URL**: the exact address people type in, without a slash at the end. If it is wrong, signing in and links in emails don't work. See [Address and HTTPS](../install/https.md).
- **Timezone**
- **User guide URL**: where the *Help* links go. The default is this guide. If you point it at your own copy, keep the same file names.
- **Terms of service URL**: shown on the login page, if set.
- **Source code link**: AdamRMS is under the AGPLv3. If you change the code, link to your version here.

## Branding

![Branding](../images/branding.png)

A name, logo and accent colour for the whole server, and a picture for the login page in place of the moving lights.

## Sign-up and sessions

- **User signup**: whether people can create accounts themselves. Having an account doesn't give access to any business.
- **Login session length**: how many days without activity until somebody has to sign in again.
- **Lock sessions to IP address**: safer, but signs people out when their address changes, which is common on phones.

## Sign-in providers

*Sign in with Google* or *Microsoft*. Create an app with them, enter its keys here, and register the redirect addresses shown beside the fields, with your own address in place of `YOURROOTURL`.

## Security

- **JWT key**: a secret that is made for you. Changing it signs out the mobile apps.
- **Content Security Policy**: tells browsers to load scripts only from this server. Recommended. If you add an analytics script, list its address under *extra sources*. Training videos from YouTube work without that.

## Telemetry and errors

*Off* sends nothing, and is the default. *Limited* and *Standard* send usage numbers to Bithell Studios, who started AdamRMS. What exactly is written beside the setting.

## Analytics

Counts which pages are opened, on your own server. Off by default.

## Audit log

Who changed what and when, in all businesses. It is always kept.
