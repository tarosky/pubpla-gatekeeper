# Development

Developer notes for PubPla Gatekeeper. For test procedures, see [TESTING.md](TESTING.md).

## Environment Setup

Requirements: Node.js 22 (see `.node-version`), PHP 7.4+, Composer, Docker.

```bash
# Install dependencies and build assets
composer install
npm install
npm run package

# Start wp-env (Basic authentication is configured automatically)
npm run start
```

Without `npm run package`, the password form still works without JS, but errors are not shown on the form. Running `npm run start` applies the Basic authentication settings after wp-env starts.

1. Access http://localhost:8888/wp-login.php
2. Enter `admin` / `admin` in the Basic authentication dialog
3. Log in to WordPress admin (initial setup required on first run)
4. Go to Plugins > Installed Plugins and activate "PubPla Gatekeeper"

### Basic Authentication Mechanism

- **`.htpasswd`**: stored in the project root
- **File mapping**: mapped to the container via `.wp-env.json`
- **`.htaccess`**: the setup script appends its rules only when necessary
- **Automation**: configured automatically by `npm run start`

To run the Basic authentication setup only:

```bash
npm run setup-auth
```

The protection scope in the development environment:

- Protected: `http://localhost:8888/wp-login.php`
- Not protected: `http://localhost:8888/` (frontend)
- Not protected: `http://localhost:8888/wp-admin/`

The setup script manages `.htaccess` rules between markers:

```apache
# //pubpla-gatekeeper START
<Files "wp-login.php">
    AuthType Basic
    AuthName "WordPress Admin Area"
    AuthUserFile /var/www/html/.htpasswd
    Require valid-user
</Files>
# //pubpla-gatekeeper END
```

### Mail (Mailpit)

`npm run start` also starts [Mailpit](https://mailpit.axllent.org/), which catches every mail the development site sends (#28). Open http://localhost:8025 to read them: unlock emails, lost password emails, administrator alerts, and Two Factor's login codes.

- `scripts/mailpit.sh` starts it with `scripts/mailpit.compose.yaml` as the compose project `pubpla-gatekeeper-mailpit`, on wp-env's Docker network (found with `wp-env install-path`). WordPress reaches it as `mailpit:1025`.
- `scripts/mu-plugins/pubpla-gatekeeper-mailpit.php` sends mail there (`phpmailer_init`) and replaces core's invalid default sender `wordpress@localhost`. It is mapped to `wp-content/mu-plugins` only in the development environment, so PHPUnit keeps core's mock mailer.
- If another project already uses the ports, change them: `MAILPIT_UI_PORT=8026 MAILPIT_SMTP_PORT=1026 npm run start`.
- `npm run stop` and `npm run destroy` remove only this project's Mailpit container. `npm run mailpit start` / `npm run mailpit stop` start or remove it alone.
- Mailpit's API (`/api/v1/messages`) can be used to read codes in scripted checks.

The development environment also activates the [Two Factor](https://wordpress.org/plugins/two-factor/) plugin. The `two_factor` feature is off by default, so admin logs in with a password. To try [two-factor authentication](#two-factor-authentication), turn it on and read the code in Mailpit:

```bash
npm run cli option update pubpla_gatekeeper_feature_two_factor 1
```

### Cleanup

```bash
# Stop wp-env (and Mailpit)
npm run stop

# Destroy wp-env (complete cleanup)
npm run destroy
```

## Lint, Test, and Build

```bash
composer lint      # PHPCS (WordPress Coding Standards)
composer phpstan   # PHPStan level 5
npm run lint       # ESLint
npm test           # PHPUnit inside wp-env (requires `npm run start`)
npm run test:multisite  # The same tests on multisite (multisite-only tests are skipped by `npm test`)
npm run package    # Build assets/js -> dist/js and generate wp-dependencies.json
```

husky + lint-staged run the linters on staged files at commit time.

JavaScript sources live in `assets/js/` and are built into `dist/js/` by [grab-deps](https://github.com/kuno1/grab-deps). Each file declares its handle and dependencies in a `/*!` header comment, and the plugin registers them from `wp-dependencies.json` on `init`. Both `dist/` and `wp-dependencies.json` are build artifacts and are not committed.

## CI/CD

- **Pull requests**: `test.yml` runs PHPUnit (PHP 7.4/8.3 × WordPress 6.6/latest, plus one multisite run), PHPCS, PHPStan, and the asset build. `Status Check` is the single required check. After CI passes, Claude reviews the PR.
- **Plugin Check**: `test.yml` also builds the plugin the same way as `deploy.yml` (without `.distignore`d files, with `readme.txt`) and runs [Plugin Check](https://wordpress.org/plugins/plugin-check/) on it with [plugin-check-action](https://github.com/WordPress/plugin-check-action). Errors fail the check; warnings are shown as annotations. `outdated_tested_upto_header` is ignored, because `wp-outdated.yml` opens an issue for it and a new WordPress release should not fail unrelated pull requests. To run it locally, build the package into a folder inside the plugin (so that wp-env can see it), and run `npm run cli plugin check wp-content/plugins/pubpla-gatekeeper/<folder>` with Plugin Check installed.
- **Merges to main**: release-drafter updates the draft release.
- **Publishing a release**: `deploy.yml` builds the plugin, converts `README.md` to `readme.txt`, writes the tag as the version, commits it to the [WordPress.org SVN repository](https://plugins.svn.wordpress.org/pubpla-gatekeeper/) (`trunk`, `tags/<version>`, and `assets`), and attaches `pubpla-gatekeeper.zip` to the release. The version in the source stays `nightly`. A version that already has a tag in SVN is not deployed again.
- **Icon and banners**: they are in `.wordpress-org/`, and a release updates them too. To update only them, run `asset-update.yml` by hand (Actions > Update WordPress.org assets). The banner's source is in `.claude/wp-org-assets/`.
- **Plugin audit**: `wp-plugin-audit.yml` runs on the 1st of every month, reads the plugin's page and support forum on WordPress.org, and opens issues. `.claude/audit-identity.md` tells it what is out of scope.

## File Structure

```
pubpla-gatekeeper/
├── pubpla-gatekeeper.php                       # Main plugin file
├── uninstall.php                               # Deletes the stored data when the plugin is deleted
├── includes/
│   ├── class-pubpla-gatekeeper.php             # Main class
│   ├── class-login-action-guard.php            # Rejects mismatched wp-login.php actions
│   ├── class-settings.php                      # Settings: features, numbers, defaults, sanitizing
│   ├── class-settings-screen.php               # Settings screen (single site and network admin)
│   ├── class-tier.php                          # Permission tiers (T0-T4)
│   ├── class-user-state.php                    # User states: lock, pending password change, demotion
│   ├── class-login-gate.php                    # Rejects locked users at authenticate
│   ├── class-lockout.php                       # Locks accounts after failed logins (#5)
│   ├── class-login-errors.php                  # Same login errors for unknown and real users (#5)
│   ├── class-unlock-token.php                  # One-time tokens for the unlock email (#5)
│   ├── class-unlock-email.php                  # Sends the unlock email and adds its token to login forms (#5)
│   ├── class-rate-counter.php                  # Site-wide counts over the last hour (#5)
│   ├── class-lockout-alert.php                 # Notifies the administrator of many failures (#5)
│   ├── class-lost-password.php                 # Same lost password response for every username (#24)
│   ├── class-two-factor.php                    # Requires 2FA for privileged users (#8)
│   ├── class-application-passwords.php         # Application passwords by tier, integration accounts (#9)
│   ├── class-application-password-notices.php  # Notices and cleanup of application passwords (#9)
│   ├── class-dormant-users.php                 # Activity and the dormant user check (#6)
│   ├── class-dormant-sweep.php                 # Daily warnings, pauses, demotions, and restore (#6)
│   ├── class-dormant-notices.php               # Warning mail and the administrator's summary (#6)
│   ├── class-command.php                       # WP-CLI commands
│   └── class-rest-post-password-override.php   # REST API endpoint for post passwords
├── assets/
│   └── js/
│       └── post-password.js                    # Frontend JavaScript (source)
├── dist/                                       # Built assets (not committed)
├── tests/                                      # PHPUnit tests
├── scripts/
│   └── setup-auth.sh                           # Basic authentication setup script
├── .github/workflows/                          # CI/CD
├── .wp-env.json                                # wp-env configuration
├── composer.json                               # PHP dev tools (PHPCS, PHPStan, PHPUnit)
├── package.json                                # npm configuration
└── .htpasswd                                   # Basic authentication credentials (development only)
```

## Settings

The settings screen is under **Settings > PubPla Gatekeeper** on single sites, and under **Network Admin > Settings > PubPla Gatekeeper** on multisite (the settings apply to the whole network). It has the feature toggles and the numbers below, and warns before a feature is turned on when it would stop something, for example how many users at each tier have application passwords. On a multisite install with several networks, the daily jobs (dormant check, application password cleanup) run only on the main network and use its settings; the screen says so on the other networks.

### Feature toggles

Each feature can be turned on or off. `PubPla_Gatekeeper_Settings::defaults()` is the only place that sets the defaults, and `PubPla_Gatekeeper_Settings::is_enabled( $feature )` is what code checks.

| Feature | Key | Default |
|---|---|---|
| Post password form via REST (Basic authentication compatibility) | `post_password` | On |
| [Login lockout](#login-lockout) per account, and the same answers for unknown and real accounts (login errors, [lost password](#lost-password)) | `lockout` | On |
| [Two-factor authentication](#two-factor-authentication) required for privileged users (needs the Two Factor plugin) | `two_factor` | Off |
| [Application passwords](#application-passwords) refused for privileged users, except integration accounts | `application_passwords` | Off |
| Application passwords turned off for everyone, including integration accounts | `disable_application_passwords` | Off |
| [Dormant users](#dormant-users) warned, paused, and demoted | `dormant_users` | Off |

Defenses that never break legitimate requests, such as the [wp-login.php action guard](#wp-loginphp-action-guard), are always on and not listed here.

A constant in `wp-config.php` fixes a feature, so the settings cannot change it (the screen shows it as fixed). The name is `PUBPLA_GATEKEEPER_FEATURE_` plus the key in upper case:

```php
define( 'PUBPLA_GATEKEEPER_FEATURE_POST_PASSWORD', false );
```

The order is constant, then the saved option, then the default. The `pubpla_gatekeeper_feature_enabled` filter runs last.

Each feature has its own option, `pubpla_gatekeeper_feature_` plus the key, stored network-wide (`get_site_option()`; a normal option on single sites). The values are 1 or 0. With WP-CLI:

```bash
# Single site
npm run cli option update pubpla_gatekeeper_feature_post_password 0
# Multisite
wp site option update pubpla_gatekeeper_feature_post_password 0
```

To change a feature for one site only, use the `pubpla_gatekeeper_feature_enabled` filter. On multisite, check the site so that the other sites keep the network setting:

```php
add_filter( 'pubpla_gatekeeper_feature_enabled', function ( $enabled, $feature ) {
	if ( 'post_password' === $feature && 3 === get_current_blog_id() ) {
		return false;
	}
	return $enabled;
}, 10, 2 );
```

Values are saved as 1 or 0 whatever is given (`"false"` and `"0"` mean off), because the options are registered with `register_setting()` on `init`, so the sanitizing also applies to WP-CLI and `update_site_option()`.

### Numbers

Periods and tiers are saved the same way, one option each. The option name is also the name of the filter that has the last word, so a site can still change the value in code:

| Setting | Option and filter | Default | Range |
|---|---|---|---|
| Tier that must use [two-factor authentication](#two-factor-authentication) (and above) | `pubpla_gatekeeper_two_factor_min_tier` | 2 | 0-4 |
| Highest tier that can use [application passwords](#application-passwords) | `pubpla_gatekeeper_application_passwords_max_tier` | 1 | -1-4 (-1: integration accounts only) |
| Days before unused application passwords are [deleted](#notices-and-cleanup) | `pubpla_gatekeeper_application_password_expire_days` | 90 | 0 or more (0 keeps them) |
| Tier checked for [dormancy](#dormant-users) (and above) | `pubpla_gatekeeper_dormant_min_tier` | 2 | 1-4 |
| Days without activity before the pause | `pubpla_gatekeeper_dormant_days` | 90 | 2 or more |
| Days before the pause that the warning is sent | `pubpla_gatekeeper_dormant_warning_days` | 14 | 1 to the pause minus 1 |
| Days after the pause before demotion | `pubpla_gatekeeper_dormant_demote_days` | 90 | 0 or more (0 never demotes) |

- `PubPla_Gatekeeper_Settings::numbers()` declares them with their defaults and ranges. Saved values outside the range are clamped, and values that are not numbers become the default.
- A range that depends on another setting (the warning must be shorter than the pause) is applied when the value is read. The screen shows the value in effect when it differs from the saved one, whether a filter or another setting changed it.

```bash
wp site option update pubpla_gatekeeper_dormant_days 120   # single sites: npm run cli option update ...
```

### How the screen saves

- Single sites use the Settings API (`options.php`, group `pubpla_gatekeeper`). Features fixed by a constant are removed from the group (`allowed_options`, priority 20, after core adds the registered settings at 10), because their disabled checkboxes are not sent and would otherwise be saved as off.
- `options.php` saves only site options, so on multisite the form posts to `edit.php?action=pubpla_gatekeeper_settings` (`network_admin_edit_{action}`), which checks the same nonce and `manage_network_options`, and saves with `update_site_option()`. Missing checkboxes are saved as off, as `options.php` does.
- `update_site_option()` compares the new value with the old one before sanitizing, and a missing option's old value is `false`, so `false` would never be saved and a feature that is on by default could not be turned off. The plugin sanitizes on `pre_update_site_option_{$option}` too.

When `post_password` is off, the form posts to core's `wp-login.php?action=postpass` and the REST route is not registered. The JS only handles forms the plugin rewrote (marked with `data-pubpla-gatekeeper="post-password"`), so core forms are submitted normally.

## Permission tiers

Protection gets stronger with the user's tier. `PubPla_Gatekeeper_Tier::of( $user )` decides it by the capabilities the user actually has, not by role names, so custom roles and `DISALLOW_FILE_MODS` are handled. The first matching tier wins:

| Tier | Any of these capabilities | Typical role |
|---|---|---|
| T4 | `install_plugins`, `upload_plugins`, `edit_plugins`, `edit_themes`, `update_core` | Administrator (single site), super admin |
| T3 | `manage_options`, `promote_users`, `create_users`, `edit_users` | Administrator |
| T2 | `edit_others_posts`, `unfiltered_html` | Editor |
| T1 | `edit_posts` | Author, contributor |
| T0 | (none) | Subscriber |

On multisite, super admins are T4, and other users get the highest tier across the sites they belong to. Users and logins are shared by the network, so logging in through a site where the user has a lower role must not weaken the protection. Core lets only super admins manage plugins and themes on multisite, so site administrators are T3.

Check a user's tier with WP-CLI:

```bash
npm run cli pubpla-gatekeeper tier admin
```

Two filters change the result:

- `pubpla_gatekeeper_tier_capabilities`: the capabilities for each tier (`array<int, string[]>`)
- `pubpla_gatekeeper_user_tier`: the final tier for a user (`int $tier, WP_User $user`). The value is clamped to 0-4.

The tier is computed on every call. Callers are login and state changes for now; add caching when something calls it on every request.

## User states

Features record what they decide about a user in `PubPla_Gatekeeper_User_State`. The state has three independent parts, so that, for example, unlocking a user does not forget that the password must be changed:

| Part | Values | Stored in | API |
|---|---|---|---|
| Login | normal / `locked` / `dormant` | user meta `_pubpla_gatekeeper_lock` (network-wide) | `lock()`, `unlock()`, `get_lock()`, `is_locked()` |
| Password change | pending / none | user meta `_pubpla_gatekeeper_password_change` (network-wide) | `require_password_change()`, `clear_password_change()`, `needs_password_change()` |
| Demotion | the original roles | user meta `{blog_prefix}pubpla_gatekeeper_demotion` (per site, like roles) | `demote()`, `restore()`, `get_demotion()` |

- Locking also destroys the user's sessions. `locked` and `dormant` behave the same; only the reason differs.
- A pending password change is cleared when the password changes (`wp_set_password`, and `profile_update` for WordPress 6.6-6.8, where `wp_update_user()` does not fire `wp_set_password`). Since WordPress 6.8, core rehashes old password hashes at login with the same password; that is not a change, so the flag stays.
- `demote()` works on the current site. On multisite it refuses sites the user does not belong to (setting a role there would add the user). It keeps the first original roles if called twice.
- `restore()` gives the roles back only if the user still has the demoted role. If an admin changed the role in between, it removes the record and fires `pubpla_gatekeeper_demotion_discarded` instead.
- Super admin status is not a role and is not touched.
- `lock()` and `unlock()` return false when the database write fails, without firing actions or destroying sessions.

Every change fires an action, so it can be sent to an audit log: `pubpla_gatekeeper_user_locked`, `_user_unlocked`, `_password_change_required`, `_password_change_cleared`, `_user_demoted`, `_user_restored` (all with the `pubpla_gatekeeper` prefix; arguments are the user ID and the record).

### Login gate

`PubPla_Gatekeeper_Login_Gate` hooks `authenticate` at priority 100, after core checks the password, so it applies to every login form, XML-RPC, and the REST API:

- Locked users are rejected with `pubpla_gatekeeper_locked`. With a wrong password, the error is the same as for users who are not locked, so the lock is not revealed. [Dormant users](#dormant-users) get `pubpla_gatekeeper_dormant` and a link by email instead.
- Then the `pubpla_gatekeeper_authenticate` filter lets features reject a login (return a `WP_Error`). Only users who passed the password check are passed to it.
- Application passwords are checked without `authenticate` on API requests, so locked users are also refused on `wp_authenticate_application_password_errors`. That hook runs after the application password matched, so a wrong password still gets core's `incorrect_password`.
- The plugin registers these hooks when its file is loaded, not on `init`, because other plugins may determine the current user (and authenticate an application password) before `init`.

The gate is always on, whatever the feature settings: a lock written by a feature stays effective after the feature is turned off. Unlock it with WP-CLI. The [unlock email](#unlock-email) is only for the login lockout and dormant users:

```bash
npm run cli pubpla-gatekeeper state admin    # lock, lockout, password_change, demoted_from (current site)
npm run cli pubpla-gatekeeper unlock admin   # also clears the login lockout
```

## Login lockout

`PubPla_Gatekeeper_Lockout` counts failed logins per account, not per IP address, because credential-stuffing attacks spread over many addresses (#5). It is a different thing from the lock in [User states](#user-states):

| | Lock (`User_State`) | Lockout |
|---|---|---|
| Set by | features (dormant users, etc.) | failed logins |
| Ends | when unlocked | 15 minutes after the last failure |
| Right password | "locked" message | not checked; the same error as a wrong password |
| Unknown usernames | not applicable | counted and locked the same way |

- After 10 failures (`pubpla_gatekeeper_lockout_threshold`), every login for the account fails with `pubpla_gatekeeper_lockout`. Failures while locked extend the lockout (`pubpla_gatekeeper_lockout_duration`, 15 minutes from the last failure).
- While locked, the password is not checked at all (`wp_authenticate_user`, which core calls just before the check). Checking it would leak whether it is right through side effects: since WordPress 6.8, a right password with an old hash is rehashed, which takes time and clears password reset keys.
- The threshold is the same for everyone. A threshold per tier would reveal which usernames exist, because unknown usernames would lock at a different count. Protect strong accounts with other means: [two-factor authentication](#two-factor-authentication).
- Unknown usernames are counted and locked like real ones. `PubPla_Gatekeeper_Login_Errors` makes the rest look the same:
  - `invalid_username`, `invalid_email`, and `incorrect_password` become one error, `pubpla_gatekeeper_invalid_credentials`.
  - For unknown usernames, a dummy hash (`pubpla_gatekeeper_dummy_hash` site option, made by `wp_hash_password()`) is checked, so the response takes as long as for a real user.
  - REST API errors for application passwords become the same error (401), including the refusal while locked, so REST does not reveal a lockout either.
  - The [lost password screen](#lost-password) answers the same for every username.
- A real user is counted by user ID, so the username and the email address share the count. If a username is another user's email address, core tries both users, so both are counted and either lockout blocks the login. Unknown values are counted by a hash of the lowercased input.
- Failures come from `wp_login_failed`, so every path through `wp_authenticate()` counts: login forms, `wp_signon()`, and XML-RPC. XML-RPC takes application passwords in the same field, so a client that keeps using a revoked application password locks the account; this cannot be told apart from guessing passwords.
- While locked, application passwords are refused on REST before they are checked (`wp_is_application_passwords_available_for_user`, only while authenticating, so a leaked one can still be revoked from the profile screen). REST failures are not counted: application passwords are random and long, so credential stuffing does not apply.
- A login with a password clears the count, including XML-RPC. A sign-in with only a cookie does not.
- Records are site transients (network-wide) named `pubpla_gatekeeper_lockout_u{ID}` or `pubpla_gatekeeper_lockout_n{hash}`. If a persistent object cache evicts one, the count starts over, so the lockout fails open. Concurrent failures may be counted as one.
- Actions: `pubpla_gatekeeper_lockout_started` (user ID or 0, the username tried, the record) and `pubpla_gatekeeper_lockout_cleared` (user ID or 0, the key).
- Administrators can unlock with `npm run cli pubpla-gatekeeper unlock <user>`.

See also [Site-wide alert](#site-wide-alert) for attacks on many accounts.

### Unlock email

`PubPla_Gatekeeper_Unlock_Email` mails the owner of a locked account a link that lets them log in while the account stays locked for everyone else. There is no button to request it, so the feature adds no way to flood a mailbox:

- A failure on a locked account sends the mail if the user has no valid token. While a token is valid (1 hour, `pubpla_gatekeeper_unlock_token_ttl`), no more mail is sent, however long the attack goes on. A failed send deletes the token, so the next failure tries again. The token is checked again just before sending, but concurrent failures can still send a few mails; only the last link works.
- The lockout message says "If this is your account, check your email" for every locked username, including unknown ones, which never get mail, and also while mail is [limited](#unlock-email).
- The mail is sent after the response (`shutdown`, after `fastcgi_finish_request()` or `litespeed_finish_request()`), because only real accounts get mail and the time to send it would reveal them. Without either function (for example, Apache with mod_php), the mail is sent before the response ends, and the timing difference stays.
- The link opens the site's usual login page: `wp_login_url()` with `?pubpla_gatekeeper_user=ID&pubpla_gatekeeper_token=...`. Opening it does not use up the token, so mail gateways that open links do no harm. The token is not passed as `key`, because `wp-login.php` treats `?key=` as a password reset. The page sends no referrer (it replaces core's `strict-origin-when-cross-origin` meta), so the URL with the token does not leak.
- While the token in the URL is valid, the token is added to the login form as a hidden field (`pubpla_gatekeeper_unlock_token`), with a message that the user can log in even while logins are paused. There is no screen of its own, so it also works with plugins that replace the login page (checked with Theme My Login and WPS Hide Login). It needs one of these hooks:

  | Login form | Hidden field | Message |
  |---|---|---|
  | `wp-login.php` and plugins that replace it | `login_form` action | `wp_login_errors` filter |
  | `wp_login_form()` | `login_form_middle` filter | `login_form_top` filter |

  A form that fires neither should call `do_action( 'login_form' )` inside `<form>`. The login page must also get the two parameters: check it if a CDN drops query strings, or if a redirect to a custom login page drops them. No cookie is used.
- While locked, posting a valid token lets the password be checked (`pubpla_gatekeeper_lockout_bypass`). The token is used up before the check, so it works once, whether the password is right or wrong. Only the row that matches the verified token is deleted, so concurrent posts of the same link pass only once. A wrong password counts as a failure, which sends a new mail.
- A login with a password deletes the token, even when the lockout record has already expired. Clearing the count (WP-CLI) also deletes it. Either way, the next attack sends a mail again.
- Tokens are stored as SHA-256 hashes with an expiry in the `_pubpla_gatekeeper_unlock_token` user meta (network-wide), one per user. A wrong token does not delete the right one.
- XML-RPC and application passwords cannot carry a token, so they keep failing while locked.
- The mail can be changed with `pubpla_gatekeeper_unlock_email` (`to`, `subject`, `message`, `headers`; the user; the link; the type, `lockout` or `dormant`). [Dormant users](#dormant-users) get the same kind of link when they enter the right password.
- At most 20 mails are sent in an hour across the site (`pubpla_gatekeeper_unlock_email_limit`; 0 means no limit). A credential-stuffing attack on thousands of accounts would otherwise send thousands of mails and use up the server's sending limit, which also stops other mail such as order notices. At the limit:
  - No more unlock mails are sent until fewer than 20 have been sent in the last hour. Every send counts, including failed ones.
  - The lockout message does not change. It always says to check email, and to wait or contact the site administrator if no email arrives. Only mails to real accounts move the count, so a message that changed at the limit would let an attacker test usernames by locking them just below it.
  - The administrator gets one notice ([Site-wide alert](#site-wide-alert)).
  - The cost: an attacker who locks 20 accounts on purpose stops the mail for real users for up to an hour. Their accounts still unlock 15 minutes after the failures stop.

### Site-wide alert

`PubPla_Gatekeeper_Lockout_Alert` mails the administrator (the network's `admin_email`; the site's on single sites):

| Notice | When | Filter |
|---|---|---|
| Many failed logins | 100 failed logins across the site in the last hour | `pubpla_gatekeeper_alert_threshold` (0 turns it off) |
| Unlock emails are paused | the [unlock email](#unlock-email) limit is reached | `pubpla_gatekeeper_unlock_email_limit` |

- Failures are counted separately from the lockout, because password spraying (a few tries on each of many accounts) never locks an account. Unknown usernames count too.
- Each notice is sent once in 24 hours (`pubpla_gatekeeper_alert_interval`, at least 1 hour), however long the attack goes on. The time is recorded before sending, so a failed send is not retried on every failure. Transients cannot be claimed atomically, so concurrent requests may rarely send the same notice twice.
- The mail can be changed or cancelled with `pubpla_gatekeeper_alert_email` (`to`, `subject`, `message`, `headers`; the type, `failures` or `unlock_email_paused`; the count). Return an empty `to` to cancel it.
- Counts use `PubPla_Gatekeeper_Rate_Counter`: 5-minute buckets in one site transient per name (`pubpla_gatekeeper_rate_login_failures`, `pubpla_gatekeeper_rate_unlock_emails`), summed over the last hour. Concurrent requests can lose a count, which is acceptable for an alert. The "Many failed logins" notice is sent during the request, because it depends only on site-wide counts; the "paused" notice is sent after the response with the unlock mails, because only real accounts trigger it.

### Lost password

`PubPla_Gatekeeper_Lost_Password` makes `wp-login.php?action=lostpassword` answer the same whether the account exists or not (#24). Core says "There is no account with that username or email address", which would undo the single login error.

- These errors redirect to `wp-login.php?checkemail=confirm` (or `redirect_to`), the same as a success: `invalid_email`, `invalidcombo` (unknown account), `no_password_reset` (`allow_password_reset` is false), and `retrieve_password_email_failure`. This happens on the `lost_password` action, which core fires with the errors before showing the form. The notices core adds after a failure when the URL has `?error=invalidkey` or `expiredkey` are ignored, because a success redirects before they are added. `redirect_to` is sanitized in `$_REQUEST` on `login_form_lostpassword`, before core reads it. Core does the redirect on success and the plugin does it on failure, so sanitizing only the plugin's side would send a crafted value (with a NUL byte, for example) to different places and reveal the account.
- Other errors, such as an empty field or a CAPTCHA added on `lostpassword_post`, are still shown, without the ones above.
- The confirmation says "If there is an account with that username or email address, we sent it an email" instead of core's "Check your email for the confirmation link".
- The mail is sent after the response, like the [unlock email](#unlock-email). The plugin notes the recipient on `retrieve_password_notification_email`, takes the arguments core passes to `wp_mail()` for that recipient (first on the `wp_mail` filter, so core's defaults are filled in), stops that call on `pre_wp_mail` (core sees a success), and sends the same arguments on `shutdown`. Mail to other recipients in between, such as an audit notice, is sent as usual. The `wp_mail` filter runs again on the real send; a plugin that changes the mail on `wp_mail` sees it twice, the first time without effect. If another plugin's `pre_wp_mail` handled the mail first (sending through an API, for example), it is not sent again.
- What is left: core still saves the reset key during the request for real accounts (one database write), so a small timing difference stays. Without `fastcgi_finish_request()` or `litespeed_finish_request()`, the mail is sent before the response ends.
- Only the lost password screen of `wp-login.php` is covered (a POST after `login_form_lostpassword`). "Send password reset" on the users screen keeps core's behavior, because the administrator needs to know whether it worked. Other forms (WooCommerce's account page, for example) are not covered.
- With the `lockout` feature off, core's behavior stays: the login errors tell unknown accounts apart anyway.

Other ways to learn which accounts exist are left to other plugins, so this one stays narrow:

- Author archives (`?author=1`) and the REST API users endpoint (`/wp/v2/users`): [Hide Author Archive](https://wordpress.org/plugins/hide-author-archive/).
- The registration form must say that a username is taken, so checking one name at a time cannot be prevented. Checking many by machine, and making the lost password form send many mails to other people's addresses, are for a CAPTCHA (Turnstile, for example) or a rate limit.

## Two-factor authentication

`PubPla_Gatekeeper_Two_Factor` requires two-factor authentication for users at T2 (editors) and above (#8). The feature (`two_factor`) is **off by default**, because turning it on where the site cannot send mail locks editors and administrators out (see below); turn it on per site after checking mail. The [Two Factor](https://wordpress.org/plugins/two-factor/) plugin (0.14 or later) does the authentication; this plugin only enforces it.

- Users at or above the tier who have no usable method get Two Factor's **email codes** (`two_factor_enabled_providers_for_user`). A method that is enabled but cannot be used, such as backup codes that are all used up, does not count. A password alone does not log them in; the code goes to the account's email address. They can add an authenticator app or a passkey from their profile, and that becomes the primary method. Nothing is saved, so a user whose role drops below the tier is no longer required. However, the profile screen shows email codes as checked, so if the user saves their profile, Two Factor stores that choice and email codes stay on until the user turns them off.
- Letting users without two-factor in to set it up is not done: whoever has the stolen password could register their own device first and take over the account.
- The tier can be changed on the [settings screen](#numbers) (`pubpla_gatekeeper_two_factor_min_tier`, 0-4, default 2). There is no per-user exemption.
- Sessions that did not pass two-factor authentication (logins from before the feature was turned on, for example) are sent to Two Factor's re-authentication (`wp-login.php?action=revalidate_2fa`) on admin screens, and refused on admin Ajax (403) and on REST requests authenticated by cookie (401, `pubpla_gatekeeper_two_factor_required`). Without this, such sessions would last up to 14 days.
- For required users, exemptions that other code adds through Two Factor's filters do not apply: `two_factor_is_required_for_user` returning false (trusted networks, for example), and `two_factor_user_api_login_enable` allowing the normal password over XML-RPC. Two Factor refuses password logins over the API for users with two-factor; application passwords still work (only for the attempt that used one, so a password login later in the same `system.multicall` is refused), and [application passwords](#application-passwords) are refused above T1 anyway.
- If Two Factor is not active (or older than 0.14), or its email provider is turned off (`two_factor_providers`, or Two Factor's own settings on a single site), nothing is enforced and administrators see a warning.
- On multisite, a subsite that turns off email codes in Two Factor's settings (0.16 or later) cannot drop two-factor for required users: the email provider is added back for them (`two_factor_providers_for_user`). Users and logins are shared by the network, so one site's setting must not open the others. Two Factor is not network-only, though: on sites where it is not active, nothing can be enforced. Network administrators see a warning until Two Factor is network-activated.

**Mail must work.** Turning this on where the site cannot send mail locks every editor and administrator out who has not set up another method. Check that the site sends mail before you turn it on (for example, with the lost password form). This is on purpose: falling back to password-only when mail fails would let an attacker skip two-factor by breaking mail delivery.

Recovery:

- A user who lost their device uses Two Factor's backup codes, if they generated them.
- Otherwise an administrator resets their methods: `wp two-factor disable <user>` (Two Factor 0.17 or later; for older versions, `wp user meta delete <user> _two_factor_enabled_providers`). The user is back on email codes, so this does not open the account to a password alone.
- If nobody can log in (mail is broken), turn the feature off with WP-CLI: `wp site option update pubpla_gatekeeper_feature_two_factor 0` (on single sites, `wp option update ...`), or define `PUBPLA_GATEKEEPER_FEATURE_TWO_FACTOR` as `false` in `wp-config.php`.

Tests use Two Factor installed by Composer from [WordPress Packagist](https://wpackagist.org/) (`vendor/wpackagist-plugin/two-factor`). `tests/bootstrap.php` loads it only on WordPress versions it supports, and `tests/TestTwoFactor.php` is skipped otherwise (for example, on WordPress 6.6 in CI). The development environment activates Two Factor and catches its mail with [Mailpit](#mail-mailpit).

## Application passwords

`PubPla_Gatekeeper_Application_Passwords` refuses application passwords for users above T1 (editors and administrators) (#9). They skip two-factor authentication and the login lockout, and changing the user's password does not revoke them, so one created on a hijacked administrator account stays a back door after the password is reset. Integrations that need a strong role use an **integration account** instead.

The feature (`application_passwords`) is **off by default**, so updating the plugin does not stop integrations that use an editor's or administrator's application password. Before turning it on, move those integrations to integration accounts: the notice below lists who still has application passwords only while the feature is on, so check with `wp user application-password list <user>`, or turn it on and fix what the notices report.

```bash
npm run cli option update pubpla_gatekeeper_feature_application_passwords 1
```

- **Using** one is refused on `wp_authenticate_application_password_errors`, after the password matched: `pubpla_gatekeeper_application_password_not_allowed` (403, with a message that asks for an integration account). A wrong password still gets the [single login error](#login-lockout), so the tier is not revealed. Core's `wp_is_application_passwords_available_for_user` is not used, because core calls it before the check (any password would reveal the tier), and because it also hides the list on the profile screen, so leftover passwords could not be deleted.
- **Listing and deleting** stay available, on the profile screen and the REST API.
- **Creating** one is refused through `create_app_password` (`map_meta_cap`, decided by the user it is created for, also when an administrator creates it), and on the "Authorize Application" screen. That screen's no-JS approval and `wp user application-password create` create it without checking capabilities; such a password is refused when used.
- REST clients usually see `rest_not_logged_in` (401) instead of the refusal, as with every application password error. The REST server forgets the "not logged in" user decided before the request was known to be REST, and core reports the application password result at `rest_authentication_errors` priority 90 only if something asked for the current user before that; usually nothing has. The plugin does not force it: browsers send the Basic authentication credentials of `wp-login.php` with other requests too, and checking them as an application password would make anonymous REST requests (the [post password form](#post-password)) fail on sites that have any application password ([#51939](https://core.trac.wordpress.org/ticket/51939)). The administrator's notice tells why instead.
- Refusals with the right credentials are not counted by the [login lockout](#login-lockout) or the [site-wide alert](#site-wide-alert), so an integration that keeps sending a refused password over XML-RPC does not lock the account owner out. XML-RPC answers every failure with "Incorrect username or password"; the notice below tells the administrator why.
- The tier can be changed on the [settings screen](#numbers) (`pubpla_gatekeeper_application_passwords_max_tier`, -1 to 4, default 1). -1 allows only integration accounts. The screen shows how many users at each tier have application passwords (integration accounts not included), so you can see who stops before saving a tier.
- `disable_application_passwords` turns them off for everyone with core's `wp_is_application_passwords_available`.

### Integration accounts

An integration account can use application passwords whatever its role, and cannot log in with a password (`pubpla_gatekeeper_integration_account`, also over XML-RPC with the account's password). To move an integration:

1. Create a user with only the role the integration needs.
2. `npm run cli pubpla-gatekeeper integration add <user>` (also logs the user out everywhere; `remove` and `list` are the other actions).
3. An administrator creates an application password for it on its profile screen (core lets users who can edit a user create one for them), and gives it to the integration.
4. Delete the application passwords of the editor or administrator that the integration used.

Which login used an application password is decided per attempt, so a password login after an application password login in the same request (XML-RPC `system.multicall`) is still refused. The flag is the `_pubpla_gatekeeper_integration` user meta (network-wide). Actions: `pubpla_gatekeeper_integration_added`, `pubpla_gatekeeper_integration_removed` (user ID).

### Notices and cleanup

`PubPla_Gatekeeper_Application_Password_Notices`:

| When | Who is told | |
|---|---|---|
| A refused application password is used | the administrator (`admin_email` of the network) | once a day per user |
| Users above the tier still have application passwords | administrators who can edit users, on the dashboard and user screens | until they are deleted or moved |
| One is created | the user (core does this since WordPress 7.2; the plugin does it for older versions) | |
| One is created for an integration account | the administrator too | an unexpected one is a sign of a hijacked administrator |
| Unused ones are deleted | the user | |

- While the feature is on, every day (WP-Cron; on multisite, only on the main site of the main network, because user meta is shared by every network), application passwords not used for 90 days are deleted (the [settings screen](#numbers), `pubpla_gatekeeper_application_password_expire_days`; 0 turns it off). "Used" is core's `last_used`, which core updates at most once a day; one never used counts from when it was created. An integration that runs less often than that needs a longer period.
- Mails can be changed or cancelled with `pubpla_gatekeeper_application_password_email` (`to`, `subject`, `message`, `headers`; the type, `refused`, `created`, `created_integration`, or `deleted`; the user; the names). An empty `to` cancels it.
- Core may get expiration dates for application passwords set when they are created ([#53995](https://core.trac.wordpress.org/ticket/53995)). That is a different thing from deleting unused ones, and both can apply.

Not done yet: limiting which REST routes an application password can reach.

## Dormant users

`PubPla_Gatekeeper_Dormant_Users` pauses accounts at T2 (editors) and above that nobody has used for a long time (#6). Accounts left behind after a project ends are a common way in: nobody notices when they are used.

The feature (`dormant_users`) is **off by default**, so updating the plugin does not pause administrators who have not logged in for a while.

```bash
npm run cli option update pubpla_gatekeeper_feature_dormant_users 1
```

| Stage | When (default) | What happens |
|---|---|---|
| Warning | 76 days after the last activity | The user gets a mail that says when logins will be paused. |
| Paused | 90 days after the last activity, and at least 14 days after the warning | Locked as `dormant` (sessions are destroyed). |
| Demoted | 90 days after the pause | Roles removed on every site, super admin status removed, application passwords deleted. |

- **Activity** is a request with a valid login cookie, written at most once a day (`_pubpla_gatekeeper_last_active` user meta). Two-factor authentication must be finished before the cookie is set, so a password alone does not count. Activity is recorded only while the feature is on, so the count starts from the time the feature was first turned on (`pubpla_gatekeeper_dormant_start` site option), or from the registration date or the last activity if later. XML-RPC logins are not counted (Tarosky's servers block `xmlrpc.php`).
- A paused user is not demoted if an application password was used within the (current) dormant period, for example after the period was made longer.
- **A warning comes first.** A user is paused only 14 days after a warning that came after their last activity, so turning the feature on never pauses anyone at once. The warning is recorded even if the mail fails, so a site that cannot send mail still pauses accounts.
- **Accounts used through application passwords are not paused or demoted.** If any of the user's application passwords was used within the last 90 days (core's `last_used`), the user is treated as a bot: the administrator is told to move the integration to an [integration account](#integration-accounts), once every 30 days. Pausing it would break the integration (with `application_passwords` off, administrators' application passwords still work). The cost: a stolen application password keeps a human account from going dormant; the `application_passwords` feature is the defense against that.
- **Integration accounts** and users below the tier are not checked. Integration accounts cannot log in with a password, and their unused application passwords are deleted by the [cleanup](#notices-and-cleanup).
- **Logging in while paused**: a wrong password gets the usual error, so the pause is not revealed. The right password gets `pubpla_gatekeeper_dormant` ("logins are paused; we sent a link") and a mail with a one-time link, the same as the [unlock email](#unlock-email) (one mail while a link is valid, the same hourly limit, sent after the response). Logging in from the link with the password ends the pause. It is not counted as a failure by the login lockout. This works even after the feature is turned off, so paused users always have a way back. A user who forgot the password resets it first.
- **The last administrator is not demoted** (on multisite, the last super admin who is not locked; also the network's admin email account and super admins fixed by `$super_admins`, which core cannot demote). The administrator is told instead, once every 30 days. Pausing still applies, because the mail brings them back.
- Demotion uses `PubPla_Gatekeeper_User_State::demote()` with no role, on every site the user belongs to, including archived ones; the user stays a member. Capabilities given directly to the user (`add_cap()`) are removed and saved too. Super admin status is removed on the network the check runs on (the main network); if core refuses (`$super_admins` is defined), nothing is changed and the administrator is told. Before pausing or demoting, the user is read again, so someone who logged in while the check was running is not stopped. A demoted user who logs in from the link has no role until an administrator restores them.

The tier and the periods are on the [settings screen](#numbers): `pubpla_gatekeeper_dormant_min_tier` (1-4, default 2), `pubpla_gatekeeper_dormant_days` (90), `pubpla_gatekeeper_dormant_warning_days` (14), `pubpla_gatekeeper_dormant_demote_days` (90; 0 never demotes).

### Daily check and WP-CLI

`PubPla_Gatekeeper_Dormant_Sweep` runs every day on WP-Cron (on multisite, only on the main site of the main network, like the application password cleanup) and mails the administrator one summary: warned, paused, demoted, not demoted, and bots. WP-Cron needs visits, so sites with few visits should run the same check from the server's cron:

```bash
wp pubpla-gatekeeper dormant check            # warn, pause, and demote; --dry-run only shows what would happen
wp pubpla-gatekeeper dormant list --format=csv # every account that can become dormant (for access reviews)
wp pubpla-gatekeeper dormant restore <user>    # unlock, and give back the roles and super admin status this feature removed
```

`restore` keeps a role an administrator changed after the demotion (`pubpla_gatekeeper_demotion_discarded`). Super admin status is given back only on the network it was removed from; elsewhere, `restore` warns and keeps the record, so run it again with that network's `--url`. Deleted application passwords cannot be restored. `--dry-run` and `list` do not save the starting point. `list` also works while the feature is off, so you can see who would be warned first (the `next` column) before turning it on. `wp pubpla-gatekeeper unlock <user>` also ends a pause, but does not give roles back.

Mails can be changed or cancelled with `pubpla_gatekeeper_dormant_email` (`to`, `subject`, `message`, `headers`; the type, `warning` or `digest`; the user or the events). The mail sent on login uses `pubpla_gatekeeper_unlock_email`, whose fourth argument is `dormant`. Actions: `pubpla_gatekeeper_user_locked` (reason `dormant`), `pubpla_gatekeeper_user_demoted` (per site), `pubpla_gatekeeper_dormant_user_demoted`.

Users whose tier comes only from the `pubpla_gatekeeper_user_tier` filter (without the capabilities) are not found by the check.

## Uninstall

`uninstall.php` deletes everything the plugin stored, on every network and site. It finds the data by prefix instead of a list, so **the name of anything the plugin stores must start with `pubpla_gatekeeper_`** (`_pubpla_gatekeeper_` for user meta; the demotion record has the site's prefix before it). `tests/TestUninstall.php` stores every kind of data and checks that nothing is left. Add new kinds of data to it.

- Demoted users stay without a role, and the record of their original roles is deleted too. Restoring them would bring back unused privileged accounts just because the plugin was deleted.
- Site transients in a persistent object cache are not in the database and are left to expire (a day at most by default).
- Do not try the deletion in the development environment: the plugin folder there is this repository, and WordPress deletes it. Install the ZIP on another site.

## Multisite

The plugin is network-only (`Network: true` in the plugin header). Core turns every activation, from the admin screen, WP-CLI, or the REST API, into network activation.

Per-site activation is not offered because the features protect users and logins, which are shared across the network:

- A user locked out, demoted, or required to use 2FA on one site could log in through another site that does not run the plugin. On subdomain installs, the auth cookie is shared across subsites (`COOKIE_DOMAIN`), so that login is valid everywhere.
- Super admins (T4) are network-wide.

Cookie constants (`COOKIEHASH`, `COOKIEPATH`, `COOKIE_DOMAIN`) are network-wide regardless of how the plugin is activated. The post password cookie is therefore shared by subsites, the same as core's `wp-login.php?action=postpass`.

If an option needs to differ per site (for example, the post password form), make it a per-site setting rather than relying on activation.

## REST API

### Post password

**POST** `/wp-json/pubpla-gatekeeper/v1/post-password/{post_id}`

```json
{
  "post_password": "test123"
}
```

Response:

```json
{
  "url": "http://localhost:8888/post-permalink/"
}
```

The password form posts here instead of `wp-login.php?action=postpass`, so it keeps working when `wp-login.php` is behind Basic authentication. On success the endpoint sets the same `wp-postpass_{COOKIEHASH}` cookie as core (`HttpOnly`, `SameSite=Lax`).

The response is JSON when the request has `Accept: application/json` (sent by the JS) or a JSON body (`Content-Type: application/json`, which HTML forms cannot send). Otherwise it is a redirect:

| Case | JSON | Form submission without JS |
|---|---|---|
| Correct password | 200 `{ "url": permalink }` | 303 to the permalink |
| Wrong password | 403 `rest_post_wrong_password` (no cookie) | 303 to the permalink (the form is shown again) |
| Empty password | 400 `rest_post_no_password` | 303 to the permalink |
| Missing or not publicly viewable post | 404 `rest_post_not_found` | 303 to the home page |

Drafts and private posts are treated as missing so that the endpoint does not reveal which post IDs exist. For the same reason, the form keeps core's `wp-login.php?action=postpass` when the post is not publicly viewable (for example, a draft preview). Only logged-in users can see such forms.

`tests/TestPostPasswordRest.php` checks that the cookie value is accepted by core's `post_password_required()`, so a change in core's hashing fails CI.

## wp-login.php action guard

Some sites protect `wp-login.php` with Basic authentication and exempt `?action=postpass`. The web server decides by the query string, but WordPress runs `$_REQUEST['action']`, so these requests pass the exemption and still reach the login process:

- `?action=postpass` with `action=login` in the POST body (the default `request_order` is `GP`, so POST wins)
- `?action=postpass&action=login` (PHP keeps the last value; the server rule may match the first)
- more than `max_input_vars` parameters before `action=postpass` (PHP drops `action`, so WordPress falls back to `login`)

`PubPla_Gatekeeper_Login_Action_Guard` rejects them with 400 on `login_init`, whatever the settings. It reads every `action` in the query string (sanitized with `wp_sanitize_redirect()`, because `sanitize_text_field()` removes anything that looks like a tag, so `?x=<&action=postpass&y=>` would hide the action) and rejects the request when they differ, when one is an array, or when they differ from the `$_REQUEST['action']` WordPress actually uses. Core screens never send such requests.

With this plugin the exemption is no longer needed (see [Post password](#post-password)), so the guard is a safety net for sites that still have it. It does not cover `?key=` and `?checkemail`, which also switch the action; resetting a password still requires a valid key.

## Readme

`README.md` is converted to `readme.txt` for WordPress.org by [fumikito/wp-readme](https://github.com/fumikito/wp-readme). Write it in the WordPress readme format:

- `#` becomes `=== ===`, `##` becomes `== ==`, `###` becomes `= =`
- Header fields end with two spaces for line breaks on GitHub
- Wrap GitHub-only content in `<!-- only:github/ -->` ... `<!-- /only:github -->`

## Troubleshooting

### docker-compose not found

```bash
# Run from the project directory
chmod +x docker-compose
PATH="$PWD:$PATH" npm run start
```

### Basic authentication not working

```bash
curl -I http://localhost:8888/wp-login.php                 # Should return 401
curl -I -u admin:admin http://localhost:8888/wp-login.php  # Should return 200
```
