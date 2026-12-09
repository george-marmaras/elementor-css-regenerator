# elementor css regenerator
This WordPress plugin automatically regenerates missing Elementor CSS files on demand and serves them directly to the browser instead of letting visitors hit broken styles or 404 errors.

# Elementor CSS Regenerator (Improved)

A WordPress plugin (`v2.0.0`) that regenerates missing Elementor stylesheet files (`post-<id>.css` and `loop-<id>.css`) on demand, prevents concurrent rebuilds with transient locks, serves cache-friendly headers, and provides both an admin UI and WP-CLI support[cite: 2].

## Features

- **On-Demand CSS Regeneration:** Intercepts requests to `/elementor/css/` and rebuilds missing `post` or `loop` CSS files using Elementor's `CSS\Post` API when the target post/template is built with Elementor[cite: 2].
- **Concurrency & Lock Handling:** Uses WordPress transients (`ecr_lock_*`) with a configurable TTL and short polling loop so parallel requests wait cleanly instead of colliding[cite: 2].
- **Cache & Conditional Headers:** Outputs `text/css` with `Cache-Control`, `Expires`, `ETag`, `Last-Modified`, and `304 Not Modified` support[cite: 2].
- **Admin Settings & Manual Trigger:** Adds **Settings → Elementor CSS Regenerator** to configure debug logging, lock TTL, and max wait time, plus a manual regeneration form for specific post/loop IDs[cite: 2].
- **WP-CLI Support:** Run `wp ecr regen <post_id> [--type=post|loop]` from the command line[cite: 2].

## Requirements

- WordPress `5.0+`[cite: 2]
- PHP `7.4+`[cite: 2]
- Elementor installed and active[cite: 2]

## Installation

1. Place the plugin file inside `wp-content/plugins/elementor-css-regenerator/` (for example, `elementor-css-regenerator.php`).
2. Activate **Elementor CSS Regenerator (Improved)** from the WordPress **Plugins** screen[cite: 2].
3. *(Optional)* Adjust lock/wait or debug settings under **Settings → Elementor CSS Regenerator**[cite: 2].

