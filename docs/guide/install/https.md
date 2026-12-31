# Address, HTTPS and Cloudflare

AdamRMS answers on port 8080 without encryption. Before anyone uses it from outside, put something in front of it that adds https. Scanning with a phone's camera only works over https.

In every case:

1. Set `CONFIG_ROOTURL` in `.env` to the exact address, e.g. `https://rms.example.com`, and run `docker compose up -d`.
2. Pass the original protocol on (`X-Forwarded-Proto`), so AdamRMS knows that the visitor uses https. The examples below do.

## What to expose

| Port | From outside? |
|---|---|
| 8080 AdamRMS | Only through the proxy or tunnel |
| 9000 MinIO, files | Only if you use [MinIO](../server/files.md#minio-beside-adamrms), through the proxy with an address of its own |
| 9001 MinIO console | **No** |
| 3306 database, Watchtower | **No**. The compose file doesn't publish them |

If the proxy runs on the same machine, close port 8080 to everybody else: in `docker-compose.yml` change `"${APP_PORT:-8080}:80"` to `"127.0.0.1:${APP_PORT:-8080}:80"`.

## Cloudflare Tunnel

Needs no open port in your router, only a domain at Cloudflare.

1. In the Cloudflare dashboard, create a tunnel and install its connector on your server.
2. Add a public hostname, e.g. `rms.example.com`, with the service `http://localhost:8080`. If the connector runs in Docker, use the address of the server instead of `localhost`.
3. With MinIO, add a second one, e.g. `files.example.com` → `http://localhost:9000`, and set `CONFIG_AWS_S3_BROWSER_ENDPOINT` to it.

Good to know:

- Leave *Lock sessions to IP address* off.
- Don't cache pages: only files under `/static-assets/` may be cached.
- Cloudflare limits the size of uploads, depending on your plan.
- Cloudflare Access in front of AdamRMS adds another login. It blocks calendar subscriptions, the public site and the mobile app unless you make exceptions for them.

## Caddy

Gets a certificate by itself. `Caddyfile`:

```
rms.example.com {
    reverse_proxy localhost:8080
}
```

## nginx

```nginx
server {
    listen 443 ssl;
    server_name rms.example.com;
    # ssl_certificate and ssl_certificate_key

    client_max_body_size 64M;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    }
}
```

## Nginx Proxy Manager

Add a proxy host with scheme `http`, the address of the server and port `8080`. Under *SSL* request a certificate and switch on *Force SSL*.

## Only in your own network

Use the server's address, e.g. `CONFIG_ROOTURL=http://192.168.1.20:8080`. Everything works except the camera scanner. Handheld scanners aren't affected.
