<?php
$configStructureArray = [
  "ROOTURL" => [
    "form" => [
      "type" => "url", // The type of field this is (secret, text, number, url, select)
      "default" => function () { // Default value for the text box
        return 'http://' . $_SERVER['HTTP_HOST'];
      },
      "name" => "Root URL", // The name of the field to be shown to the user
      "description" => "The URL of the site that is used as a point of reference for all links and emails. This is an important URL, because if it is misconfigured it will prevent you from logging in. It is probably https://yourdomain.com or https://yourdomain.com/adamrms or http://localhost:8080. It must not end in a trailing slash.", // A description of the field to be shown to the user
      "group" => "General", // The group this field belongs to
      "required" => true, // Is this value required? Or can it be left blank
      "maxlength" => 255, // This is the maximum length of the string (if of string type)
      "minlength" => 10, // This is the minimum length of the string (if of string type)
      "options" => [], // An array of options that can be selected for a select dropdown
      "verifyMatch" => function ($value, $options) { // A filter which takes the value provided by the user, the options array in the config, and returns an array with the following keys: valid, value, error
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue !== false) return ["valid" => true, "value" => rtrim($checkedValue, '/'), "error" => null];
        else return ["valid" => false, "value" => null, "error" => "Invalid URL"];
      },
    ],
    "specialRequest" => false, // Should this value by downloaded for every single pageload? True is reccomended for values that are used by every single page or are used by twig, and so should be taken from the database in a bulk call to improve performance
    "default" => false, // Default value if one is not in the database (false to fail if not in database)
    "envFallback" => "CONFIG_ROOTURL", // If the value isn't in the database, use this environment variable (false to not use one)
  ],
  "TIMEZONE" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Europe/London";
      },
      "name" => "Timezone",
      "group" => "General",
      "description" => "The timezone to use for AdamRMS",
      "required" => true,
      "maxlength" => 1000,
      "minlength" => 1,
      "options" => DateTimeZone::listIdentifiers(DateTimeZone::ALL),
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid timezone"];
      }
    ],
    "specialRequest" => false,
    "default" => "Europe/London",
    "envFallback" => false,
  ],
  "EMAILS_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Email sending",
      "group" => "Email",
      "description" => "Should AdamRMS send emails to users? If this is enabled then a provider must be setup below. Enabling this option will also require users to verify their email addresses on signup.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_EMAILS_ENABLED",
  ],
  "EMAILS_PROVIDER" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "SMTP";
      },
      "name" => "Email provider",
      "group" => "Email",
      "description" => "Which provider should AdamRMS use to send emails to users? This option is ignored if email sending is disabled.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 4,
      "options" => ["Sendgrid", "Mailgun", "Postmark", "SMTP", "Cloudflare"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "SMTP",
    "envFallback" => "CONFIG_EMAILS_PROVIDER",
  ],
  "EMAILS_FROMEMAIL" => [
    "form" => [
      "type" => "email",
      "default" => function () {
        return "adamrms@example.com";
      },
      "name" => "From email address",
      "group" => "Email",
      "description" => "The email address to send emails from",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_EMAIL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid email address"];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_EMAILS_FROM_EMAIL",
  ],
  "EMAILS_PROVIDERS_APIKEY" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "";
      },
      "name" => "Email Service API key",
      "group" => "Email",
      "description" => "If Sendgrid, Mailgun, Postmark or Cloudflare is selected above, the API key/token to use to send emails",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "bCMS__SendGridAPIKEY",
  ],
  "EMAILS_PROVIDERS_MAILGUN_LOCATION" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "";
      },
      "name" => "Mailgun Server Location",
      "group" => "Email",
      "description" => "If Mailgun is selected above, whether to use the US or EU Mailgun servers",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => ["US", "EU"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "EMAILS_PROVIDERS_CLOUDFLARE_ACCOUNT_ID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Cloudflare Account ID",
      "group" => "Email",
      "description" => "If Cloudflare is selected above, the Cloudflare Account ID to use for sending emails",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_EMAILS_CLOUDFLARE_ACCOUNT_ID",
  ],
  "EMAILS_SMTP_SERVER" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "smtp.example.com";
      },
      "name" => "SMTP server address",
      "group" => "Email",
      "description" => "If SMTP is selected above, the SMTP server to send emails from",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_EMAILS_SMTP_SERVER",
  ],
  "EMAILS_SMTP_USERNAME" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "user@example.com";
      },
      "name" => "SMTP server username",
      "group" => "Email",
      "description" => "If SMTP is selected above, the username to connect to the SMTP server with",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "EMAILS_SMTP_PASSWORD" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "password";
      },
      "name" => "SMTP server password",
      "group" => "Email",
      "description" => "If SMTP is selected above, the password to connect to the SMTP server with",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "EMAILS_SMTP_PORT" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 465;
      },
      "name" => "SMTP server port",
      "group" => "Email",
      "description" => "If SMTP is selected above, the port to connect to the SMTP server on",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => 465,
    "envFallback" => "CONFIG_EMAILS_SMTP_PORT",
  ],
  "EMAILS_SMTP_ENCRYPTION" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "SSL";
      },
      "name" => "SMTP encryption type",
      "group" => "Email",
      "description" => "If SMTP is selected above, the encryption type to use when connecting to the SMTP server",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => ["None", "SSL", "TLS"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "SSL",
    "envFallback" => false,
  ],
  "EMAILS_FOOTER" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Email Footer",
      "group" => "Email",
      "description" => "Footer for emails.",
      "required" => false,
      "maxlength" => 65535,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => "<br/>AdamRMS is a fully-featured asset, project and rental management platform for Theatre, AV & Broadcast. To find out more about what it could do for your business, visit <a href=\"https://open-source.adam-rms.com\">open-source.adam-rms.com</a>.",
    "envFallback" => false,
  ],
  "ERRORS_PROVIDERS_SENTRY" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "";
      },
      "name" => "Sentry.io API key",
      "group" => "Error Handling",
      "description" => "The Sentry.io API key to use to send log errors to Sentry.io - this is normally only used if you are developing AdamRMS",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => "bCMS__SENTRYLOGIN",
  ],
  "AUTH_SIGNUP_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Enabled";
      },
      "name" => "User Signup",
      "group" => "Security & Login",
      "description" => "Can new users create an account? Disabling this means new users can't sign up themselves.",
      "required" => true,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Enabled",
    "envFallback" => "CONFIG_SIGNUP_ENABLED",
  ],
  "AUTH_JWTKey" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        $characters = 'ABCDEFGHKMNOPQRSTUVWXYZ0123456789';
        $charactersLength = strlen($characters);
        $randomString = '';
        for ($i = 0; $i < 64; $i++) {
          $randomString .= $characters[rand(0, $charactersLength - 1)];
        }
        return $randomString;
      },
      "name" => "JWT Key",
      "group" => "Security & Login",
      "description" => "The JWT key to use for signing JWTs. This should be a random value that you keep secret of 64 characters. If you are setting up AdamRMS for the first time, then the default generated value will be fine. Changing this later will invalidate all existing JWTs.",
      "required" => true,
      "maxlength" => 64,
      "minlength" => 64,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => "/^[A-Z0-9]+$/"]]);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => null, "error" => "Invalid JWT key"];
      }
    ],
    "specialRequest" => false,
    "default" => false,
    "envFallback" => "CONFIG_AUTH_JWTKey",
  ],
  "AUTH_NEXTHASH" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "sha256";
      },
      "name" => "Next password hashing algorithm",
      "group" => "Security & Login",
      "description" => "The hashing algorithm to use for new passwords. Changing this will not require users to change their passwords, but it will change the hashing algorithm the next time a given user changes their password.",
      "required" => false,
      "maxlength" => 6,
      "minlength" => 6,
      "options" => ["sha256", "sha512"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid hashing algorithm"];
      }
    ],
    "specialRequest" => false,
    "default" => "sha256",
    "envFallback" => false,
  ],
  "CSP_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Content Security Policy",
      "group" => "Security & Login",
      "description" => "Whether to send a Content-Security-Policy header with every page response. Enabling this improves security. Your file storage endpoints are allowed automatically; anything else your pages load from another site (such as an analytics script) must be listed in the extra sources setting below.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_CSP_ENABLED",
  ],
  "AUTH_SESSION_LIFETIME_DAYS" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 7;
      },
      "name" => "Login session length (days)",
      "group" => "Security & Login",
      "description" => "How long a login lasts before the user has to sign in again. The clock is reset by activity, so someone using the site is never signed out mid-task - only this many days of complete inactivity will end the session. Applies to the browser session and the mobile app. Emailed magic login links always expire after 12 hours regardless of this setting.",
      "required" => true,
      "maxlength" => 3,
      "minlength" => 1,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (!is_numeric($value)) return ["valid" => false, "value" => null, "error" => "Must be a whole number of days"];
        $days = intval($value);
        if ($days < 1 or $days > 365) return ["valid" => false, "value" => null, "error" => "Must be between 1 and 365 days"];
        return ["valid" => true, "value" => (string) $days, "error" => null];
      }
    ],
    "specialRequest" => false,
    "default" => 7,
    "envFallback" => "CONFIG_AUTH_SESSION_LIFETIME_DAYS",
  ],
  "AUTH_SESSION_BIND_IP" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Lock sessions to IP address",
      "group" => "Security & Login",
      "description" => "Whether a login is tied to the IP address it was created from. Disabled (the default) keeps people signed in when their address changes: switching between Wi-Fi and mobile data, a VPN, a provider handing out a new address, or a site behind Cloudflare seeing them over IPv6 one time and IPv4 the next. Enabled limits what a stolen session cookie or app login could do, at the price of signing people out whenever their address changes.",
      "required" => true,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_AUTH_SESSION_BIND_IP",
  ],
  "CSP_EXTRA_SOURCES" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Content Security Policy extra sources",
      "group" => "Security & Login",
      "description" => "Extra sites that pages may load scripts, styles, fonts, images and frames from and connect to when the Content Security Policy is enabled, separated by spaces (400 characters at most). For example: https://analytics.example.com https://*.example.org",
      "required" => false,
      "maxlength" => 400, // Each source goes into six directives of the header, and proxies limit how large a response's headers can be (nginx: 4k or 8k by default)
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $sources = preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($sources as $source) {
          if (!preg_match('/^((https?|wss?):\/\/)?(\*\.)?[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*(:\d{1,5})?$/', $source)) return ["valid" => false, "value" => null, "error" => "Each source must be a site address such as https://example.com or https://*.example.com"];
        }
        return ["valid" => true, "value" => implode(" ", $sources), "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => "CONFIG_CSP_EXTRA_SOURCES",
  ],
  "AUTH_PROVIDERS_GOOGLE_KEYS_ID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Google Auth Key",
      "group" => "Authentication",
      "description" => "The ID key for Google authentication. When configuring Google authentication, set the redirect URIs to https://YOURROOTURL/login/oauth/google.php and https://YOURROOTURL/api/account/oauth-link/google.php",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AUTH_PROVIDERS_GOOGLE_KEYS_SECRET" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Google Auth Secret",
      "group" => "Authentication",
      "description" => "The secret key for Google authentication.",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AUTH_PROVIDERS_GOOGLE_SCOPE" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return 'https://www.googleapis.com/auth/userinfo.profile https://www.googleapis.com/auth/userinfo.email';
      },
      "name" => "Google Auth Scope",
      "group" => "Authentication",
      "description" => "The scope for Google authentication. You would only usually change this if you are developing AdamRMS.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => 'https://www.googleapis.com/auth/userinfo.profile https://www.googleapis.com/auth/userinfo.email',
    "envFallback" => false,
  ],
  "AUTH_PROVIDERS_MICROSOFT_APP_ID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Microsoft Auth App ID",
      "group" => "Authentication",
      "description" => "The App ID key for Microsoft authentication. When configuring Microsoft authentication, set the redirect URIs to https://YOURROOTURL/login/oauth/microsoft.php and https://YOURROOTURL/api/account/oauth-link/microsoft.php",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Microsoft Auth Secret",
      "group" => "Authentication",
      "description" => "The secret key for Microsoft authentication.",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "PROJECT_NAME" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "AdamRMS";
      },
      "name" => "Whitelabel project name override",
      "description" => "What do you call AdamRMS within your organisation?",
      "group" => "Customisation",
      "required" => false,
      "maxlength" => 20,
      "minlength" => 2,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => "/^[a-zA-Z0-9_ ]+$/"]]);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => null, "error" => "Invalid name"];
      }
    ],
    "specialRequest" => false,
    "default" => "AdamRMS",
    "envFallback" => "CONFIG_PROJECT_NAME",
  ],
  // Branding (fork): server-wide, for every business. Empty keeps the AdamRMS look
  "BRANDING_TITLE" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Branding: header title",
      "description" => "The name shown in the header, the browser tab and the login page. Leave empty to use the project name.",
      "group" => "Customisation",
      "required" => false,
      "maxlength" => 40,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $value));
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => "",
    "envFallback" => "CONFIG_BRANDING_TITLE",
  ],
  "BRANDING_ACCENT_COLOUR" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Branding: accent colour",
      "description" => "The interface's accent colour - the active menu item, primary buttons, links and highlights - as a hex colour like #f998b1. Leave empty for the AdamRMS colours.",
      "group" => "Customisation",
      "required" => false,
      "maxlength" => 7,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $value = strtolower(trim((string) $value));
        if (preg_match('/^#?([0-9a-f]{3})$/', $value, $short)) $value = "#" . $short[1][0] . $short[1][0] . $short[1][1] . $short[1][1] . $short[1][2] . $short[1][2];
        elseif (preg_match('/^#?([0-9a-f]{6})$/', $value, $long)) $value = "#" . $long[1];
        else return ["valid" => false, "value" => null, "error" => "Please give a hex colour like #f998b1"];
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => "",
    "envFallback" => "CONFIG_BRANDING_ACCENT_COLOUR",
  ],
  "BRANDING_LOGO" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Branding: logo",
      "description" => "The logo in the header and on the login page: an https:// link to an image, a path on this server starting with /, or a data:image/... URL. Square images look best in the header. Leave empty for the AdamRMS logo.",
      "group" => "Customisation",
      "required" => false,
      "maxlength" => 60000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $value = trim((string) $value);
        if (preg_match('#^data:image/(png|jpeg|gif|webp|svg\+xml);base64,[A-Za-z0-9+/]+=*$#', $value)) return ["valid" => true, "value" => $value, "error" => ''];
        if (preg_match('#^/(?!/)[^\s"\'<>\\\\]*$#', $value)) return ["valid" => true, "value" => $value, "error" => ''];
        if (filter_var($value, FILTER_VALIDATE_URL) and preg_match('#^https://[^\s"\'<>\\\\]+$#i', $value)) return ["valid" => true, "value" => $value, "error" => ''];
        return ["valid" => false, "value" => null, "error" => "Please give an https:// link, a path starting with /, or a base64 data:image URL"];
      }
    ],
    "specialRequest" => false,
    "default" => "",
    "envFallback" => "CONFIG_BRANDING_LOGO",
  ],
  "BRANDING_LOGIN_BACKGROUND" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Branding: login page background",
      "description" => "An image shown on the login pages instead of the moving heads.",
      "group" => "Customisation",
      "required" => false,
      "maxlength" => 1400000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        require_once __DIR__ . '/../LoginBackground.php';
        $value = trim((string) $value);
        if (LoginBackground::valid($value)) return ["valid" => true, "value" => $value, "error" => ''];
        return ["valid" => false, "value" => null, "error" => "Please use a PNG, JPG or WebP image"];
      }
    ],
    "specialRequest" => true, // Up to 1.4 MB, and only the login pages need it
    "default" => "",
    "envFallback" => "CONFIG_BRANDING_LOGIN_BACKGROUND",
  ],
  "LINKS_USERGUIDEURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return "https://github.com/jogaxell/adam-rms/blob/main/docs/guide/";
      },
      "name" => "User guide URL",
      "group" => "Customisation",
      "description" => "Where the Help links go: the folder with the guide's pages (docs/guide in the repository)",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid URL"];
      }
    ],
    "specialRequest" => false,
    "default" => "https://github.com/jogaxell/adam-rms/blob/main/docs/guide/",
    "envFallback" => false,
  ],
  "LINKS_SUPPORTURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return "https://open-source.adam-rms.com/support/";
      },
      "name" => "Support URL",
      "group" => "Customisation",
      "description" => "The URL for links to the support page",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid URL"];
      }
    ],
    "specialRequest" => false,
    "default" => "https://open-source.adam-rms.com/support/",
    "envFallback" => false,
  ],
  "LINKS_TERMSOFSERVICEURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return null;
      },
      "name" => "Terms of service URL",
      "group" => "Customisation",
      "description" => "The URL to the terms of service page. This is linked to from the login page. If this is not set, the link will not be shown.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid URL"];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "FOOTER_ANALYTICS" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Analytics Tracking Links",
      "group" => "Customisation",
      "description" => "Code to insert into the footer of all pages, such as a Google Analytics tracking link",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "ANALYTICS_RETENTION_DAYS" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 90;
      },
      "name" => "Days to keep page view history",
      "group" => "Customisation",
      "description" => "Every page view and API call is recorded for the server analytics pages. Records older than this many days are deleted automatically, a few thousand at a time. Set to 0 to keep them forever.",
      "required" => false,
      "maxlength" => 5,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = ctype_digit((string) $value);
        return ["valid" => $valid, "value" => $valid ? intval($value) : "", "error" => $valid ? '' : "Must be a whole number of days, or 0 to keep records forever"];
      }
    ],
    "specialRequest" => false,
    "default" => 90,
    "envFallback" => "CONFIG_ANALYTICS_RETENTION_DAYS",
  ],
  "LINKS_SOURCECODEURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return "https://github.com/jogaxell/adam-rms";
      },
      "name" => "Source code link",
      "group" => "Customisation",
      "description" => "Shown in the footer and on the login page. AdamRMS is licensed under the AGPLv3, which requires offering the source code of the version you run to everyone using it over the network: if you change the code, link to your own copy here.",
      "required" => false,
      "maxlength" => 500,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = filter_var($value, FILTER_VALIDATE_URL) !== false and preg_match('#^https?://#i', $value);
        return ["valid" => $valid, "value" => $value, "error" => $valid ? '' : "Must be a web address starting with http:// or https://"];
      }
    ],
    "specialRequest" => false,
    "default" => "https://github.com/jogaxell/adam-rms",
    "envFallback" => false,
  ],
  "BACKUPS_INTERVAL_HOURS" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 24;
      },
      "name" => "Hours between automatic backups",
      "group" => "Backups & updates",
      "description" => "AdamRMS backs up its database into the file storage (S3 bucket or local folder, under backups/) every this many hours. A backup is also made before every update that changes the database. 0 turns the automatic backups off.",
      "required" => false,
      "maxlength" => 4,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = ctype_digit((string) $value);
        return ["valid" => $valid, "value" => $valid ? intval($value) : "", "error" => $valid ? '' : "Must be a whole number of hours, or 0 for no automatic backups"];
      }
    ],
    "specialRequest" => false,
    "default" => 24,
    "envFallback" => false,
  ],
  "BACKUPS_KEEP" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 14;
      },
      "name" => "Backups to keep",
      "group" => "Backups & updates",
      "description" => "How many scheduled and hand-made backups are kept; older ones are deleted. Backups made before an update or a restore are kept twice as long. 0 keeps every backup.",
      "required" => false,
      "maxlength" => 4,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = ctype_digit((string) $value);
        return ["valid" => $valid, "value" => $valid ? intval($value) : "", "error" => $valid ? '' : "Must be a whole number, or 0 to keep every backup"];
      }
    ],
    "specialRequest" => false,
    "default" => 14,
    "envFallback" => false,
  ],
  "UPDATES_REPOSITORY" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "jogaxell/adam-rms";
      },
      "name" => "Where updates come from",
      "group" => "Backups & updates",
      "description" => "The GitHub repository (owner/name) whose releases the Updates page checks for new versions.",
      "required" => false,
      "maxlength" => 200,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = $value === "" || preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $value);
        return ["valid" => (bool) $valid, "value" => $value, "error" => $valid ? '' : "Must look like owner/repository"];
      }
    ],
    "specialRequest" => false,
    "default" => "jogaxell/adam-rms",
    "envFallback" => false,
  ],
  "UPDATES_WATCHTOWER_URL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return "";
      },
      "name" => "Watchtower address",
      "group" => "Backups & updates",
      "description" => "Where the Update now button asks Watchtower (in HTTP API mode) to update AdamRMS, such as http://adamrms_watchtower:8080 inside Docker. Empty hides the button: then update with docker compose pull and up.",
      "required" => false,
      "maxlength" => 500,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = $value === "" || preg_match('#^https?://[^\s]+$#i', $value);
        return ["valid" => (bool) $valid, "value" => rtrim($value, "/"), "error" => $valid ? '' : "Must be a web address starting with http:// or https://"];
      }
    ],
    "specialRequest" => false,
    "default" => "",
    "envFallback" => false,
  ],
  "UPDATES_WATCHTOWER_TOKEN" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "";
      },
      "name" => "Watchtower token",
      "group" => "Backups & updates",
      "description" => "The WATCHTOWER_HTTP_API_TOKEN set on the Watchtower container.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "ANALYTICS_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Enabled";
      },
      "name" => "Record page views and API calls",
      "group" => "Telemetry",
      "description" => "Disabled records no page views or API calls at all (the server analytics pages then stay empty) and leaves out the footer analytics code. The audit log of changes is kept either way.",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Enabled",
    "envFallback" => false,
  ],
  "FILES_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "File storage enabled",
      "group" => "File Storage",
      "description" => "Whether file storage is enabled or disabled. If disabled, AdamRMS will not allow users to upload files.",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_FILES_ENABLED",
  ],
  "FILES_STORAGE_DRIVER" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "S3";
      },
      "name" => "File storage driver",
      "group" => "File Storage",
      "description" => "Where uploaded files are kept: in an S3-compatible bucket (AWS S3, Backblaze B2, Cloudflare R2, MinIO etc.), or in a folder on this server (Local), which needs no other service. Changing this only affects new uploads - existing files stay where they are, and can be moved with bin/file-storage.php.",
      "required" => false,
      "maxlength" => 5,
      "minlength" => 2,
      "options" => ["S3", "Local"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "S3",
    "envFallback" => "CONFIG_FILES_STORAGE_DRIVER",
  ],
  "FILES_LOCAL_PATH" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return dirname(__DIR__, 4) . "/storage";
      },
      "name" => "Local file storage folder",
      "group" => "File Storage",
      "description" => "For the Local storage driver: the absolute path of the folder on this server to keep uploaded files in. It must be writable by the web server, should be outside the web root, and should be backed up. In Docker, mount a volume here.",
      "required" => false,
      "maxlength" => 1024,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $value = rtrim(trim($value), "/\\");
        if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $value)) return ["valid" => false, "value" => null, "error" => "The folder must be an absolute path"];
        if (!is_dir($value) and !@mkdir($value, 0775, true)) return ["valid" => false, "value" => null, "error" => "The folder doesn't exist and couldn't be created"];
        if (!is_writable($value)) return ["valid" => false, "value" => null, "error" => "The web server can't write to the folder"];
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => dirname(__DIR__, 4) . "/storage",
    "envFallback" => "CONFIG_FILES_LOCAL_PATH",
  ],
  "AWS_S3_KEY" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return getenv('bCMS__AWS_SERVER_KEY');
      },
      "name" => "AWS Server Key",
      "group" => "File Storage",
      "description" => "The AWS server key.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_S3_KEY",
  ],

  "AWS_S3_SECRET" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS Server Secret Key",
      "group" => "File Storage",
      "description" => "The AWS server secret key.",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_S3_SECRET",
  ],

  "AWS_S3_BUCKET" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS S3 Bucket Name",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket name.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_S3_BUCKET",
  ],

  "AWS_S3_BROWSER_ENDPOINT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "https://s3.us-east-1.amazonaws.com";
      },
      "name" => "AWS S3 Bucket Browser Endpoint",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket endpoint, which must be accessible over the internet for user browsers to upload files",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "https://s3.us-east-1.amazonaws.com",
    "envFallback" => "CONFIG_AWS_S3_BROWSER_ENDPOINT",
  ],
  "AWS_S3_SERVER_ENDPOINT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "https://s3.us-east-1.amazonaws.com";
      },
      "name" => "AWS S3 Bucket Server Endpoint",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket endpoint for the server to use to upload files - this is almost certainly the same as the above, except in some very specific circumstances such as running in docker containers.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "https://s3.us-east-1.amazonaws.com",
    "envFallback" => "CONFIG_AWS_S3_SERVER_ENDPOINT",
  ],
  "AWS_S3_ENDPOINT_PATHSTYLE" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Should path-style requests be sent to the upload endpoint?",
      "group" => "File Storage",
      "description" => "This should be disabled for almost all providers",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Disabled",
    "envFallback" => "CONFIG_AWS_S3_ENDPOINT_PATHSTYLE",
  ],

  "AWS_S3_REGION" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "us-east-1";
      },
      "name" => "AWS S3 Bucket Region",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket region.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "us-east-1",
    "envFallback" => "CONFIG_AWS_S3_REGION",
  ],
  "AWS_CLOUDFRONT_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "AWS CloudFront Enabled",
      "group" => "File Storage",
      "description" => "Whether AWS CloudFront is enabled.",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Disabled",
    "envFallback" => false,
  ],

  "AWS_CLOUDFRONT_PRIVATEKEY" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS CloudFront Private Key",
      "group" => "File Storage",
      "description" => "The AWS CloudFront private key.",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => str_replace('\n', "\n", str_replace('"', '', $value)), "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AWS_CLOUDFRONT_KEYPAIRID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS CloudFront Key Pair ID",
      "group" => "File Storage",
      "description" => "The AWS CloudFront key pair ID.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AWS_CLOUDFRONT_ENDPOINT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS S3 CDN Endpoint",
      "group" => "File Storage",
      "description" => "The AWS S3 CDN endpoint. This is the URL that users will access the files from: it may be cloudfront, or it may be s3/an alternative.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_CLOUDFRONT_ENDPOINT",
  ],

  "CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Cloudflare Image Transformation Domain",
      "group" => "File Storage",
      "description" => "The domain for Cloudflare Image Transformations, used to optimise image delivery. When set, image file URLs will be routed through Cloudflare. For example: https://cdn.yourdomain.com",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if ($value === null) {
          return ["valid" => true, "value" => null, "error" => ''];
        }

        $value = trim($value);

        if ($value === '') {
          return ["valid" => true, "value" => '', "error" => ''];
        }

        if (!filter_var($value, FILTER_VALIDATE_URL)) {
          return ["valid" => false, "value" => $value, "error" => 'Please enter a valid URL including http:// or https://'];
        }

        $parsedUrl = parse_url($value);

        if (
          $parsedUrl === false ||
          !isset($parsedUrl['scheme']) ||
          !isset($parsedUrl['host']) ||
          isset($parsedUrl['query']) ||
          isset($parsedUrl['fragment']) ||
          isset($parsedUrl['user']) ||
          isset($parsedUrl['pass']) ||
          (isset($parsedUrl['path']) && $parsedUrl['path'] !== '/')
        ) {
          return ["valid" => false, "value" => $value, "error" => 'Please enter only the domain URL, for example https://cdn.yourdomain.com'];
        }
        return ["valid" => true, "value" => rtrim($value, '/'), "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN",
  ],

  "NEW_INSTANCE_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Enabled";
      },
      "name" => "Allow all users to create new instances",
      "group" => "Businesses",
      "description" => "Controls whether users are allowed to create new instances themselves, or whether this must be done by an administrator. ",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Enabled",
    "envFallback" => false,
  ],
  "NEW_INSTANCE_SUSPENDED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Do not suspend";
      },
      "name" => "Suspend new instances by default",
      "group" => "Businesses",
      "description" => "When a new instance is created, whether it should be suspended by default. This can be used to prevent new instances from being created until they have been reviewed by a server administrator",
      "required" => false,
      "maxlength" => 20,
      "minlength" => 1,
      "options" => ["Do not suspend", "Suspended"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Do not suspend",
    "envFallback" => false,
  ],
  "NEW_INSTANCE_SUSPENDED_REASON" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "until a server administrator has approved it.";
      },
      "name" => "Suspension reason for new instances",
      "group" => "Businesses",
      "description" => "When a new instance is suspended using the option above, what reason should be given to the user? This can be used to explain why their instance is suspended, and what they need to do to get it unsuspended.",
      "required" => false,
      "maxlength" => 180,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "",
    "envFallback" => false,
  ],
  "TELEMETRY_MODE" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Off";
      },
      "name" => "Send anonymous usage statistics to Bithell Studios?",
      "group" => "Telemetry",
      "description" => "Off sends nothing. Limited sends this installation's address, version and number of businesses once a day; Standard also the number of users and assets and their weight.",
      "link" => ["url" => "https://telemetry.bithell.studio/privacy-and-security", "text" => "Privacy and security"],
      "setup" => true, // Asked on the first setup screen although it isn't required
      "required" => false,
      "maxlength" => 10,
      "minlength" => 3,
      "options" => ["Off", "Limited", "Standard"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Off",
    "envFallback" => false,
  ],
  "TELEMETRY_SHOW_URL" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Enabled";
      },
      "name" => "Show this installation url in list of installations",
      "group" => "Telemetry",
      "setup" => true,
      "telemetryOnly" => true, // Hidden while telemetry is off
      "description" => "Should the URL of this installation be shown in a table of installations on the telemetry server? If disabled, the installation is still counted in the public statistics, but its url and notes (set below) are not shown in the list of installations.",
      "required" => false,
      "maxlength" => 10,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Enabled",
    "envFallback" => false,
  ],
  "TELEMETRY_NOTES"  => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Telemetry Installation Notes",
      "group" => "Telemetry",
      "setup" => true,
      "telemetryOnly" => true,
      "description" => "A note to show on the public telemetry dashboard to associate with this installation. This could be the name of the main business. This is only shown publicly if the above option (show url) is enabled.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "TELEMETRY_NANOID"  => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Telemetry NanoID",
      "group" => "Telemetry",
      "description" => "ID to associate with this installation on the telemetry server. It's made automatically once telemetry is switched on.",
      "hidden" => true, // Not on the setup screen or the config page; can still be set as CONFIG_TELEMETRY_NANOID
      "required" => false,
      "maxlength" => 21,
      "minlength" => 21,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
];
