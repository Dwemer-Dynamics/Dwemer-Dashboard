# Image asset sources

Provenance for the homepage card-effect art and header logo. These images are
third-party material: they are not covered by this project's GPL licence and
keep their owners' terms (see [LICENSING.md](../LICENSING.md)). No licence is
claimed or granted here.

## Card effects (`card-effects/`)

Cropped, resized and re-encoded from the games or from UESP-hosted images.
Used only as decorative layers or CSS masks on the official mod cards.

| File | Game | Source |
| --- | --- | --- |
| `chim-dragon-flight.png` | Skyrim (Bethesda) | UESP in-game screenshot [SR-creature-Odahviing.jpg](https://en.uesp.net/wiki/File:SR-creature-Odahviing.jpg); silhouette cut out, alpha used as a mask |
| `chim-dragon-fus.png`, `chim-dragon-ro.png`, `chim-dragon-dah.png` | Skyrim dragon script (Bethesda) | UESP letter tracings `Lore-dragon-F/U/S/R/O/D/A/H.svg` (images.uesp.net), composed into words and rasterised |
| `lorkhan-dagoth-ur.webp` | Morrowind (Bethesda) | UESP in-game screenshot [MW-creature-Dagoth_Ur.jpg](https://en.uesp.net/wiki/File:MW-creature-Dagoth_Ur.jpg) |
| `dialectic-reel.webp`, `dialectic-cabinet-wood.webp` | Fallout: New Vegas (Bethesda / Obsidian) | Game texture `Fallout - Textures.bsa`: `textures/clutter/casino/ultra_slot_machine05_d.dds` |
| `dialectic-tops-logo.webp` | Fallout: New Vegas (Bethesda / Obsidian) | Game texture `Fallout - Textures.bsa`: `textures/clutter/casino/nvslotmachinetopslogo_d.dds` |
| `stobe-sand.webp` | Kenshi (Lo-Fi Games) | Game file `data/gui/gfx/SandyGround.dds` |
| `stobe-rust.webp` | Kenshi (Lo-Fi Games) | Game file `data/gui/gfx/Kenshi_UI.png` |

Game screenshots, textures and script remain the property of their
publishers; see the linked UESP file pages for UESP's hosting terms.

## Official card art

| File | Source |
| --- | --- |
| `echoes-rail.jpg` | Mirthwood: Echoes key art supplied by Dwemer Dynamics; byte-identical copy of the DwemerDistro launcher asset `Assets/GameCenter/echoes-hero.jpg` (1216x684 JPEG) |
| `echoes-icon.png` | Mirthwood: Echoes rosehip bramble wreath emblem supplied by Dwemer Dynamics (1254x1254 RGBA master); premultiplied-alpha Lanczos resize to 128x128 RGBA PNG with transparent background, no redesign or palette change. Shown as the ECHOES card's small label emblem |

The ECHOES card effect (fireflies, leaves, echo ripples, border) is drawn
with CSS and inline SVG only and adds no image files.

## Header logo

| File | Source |
| --- | --- |
| `ploofy-logo.png` | Ploofy.ai logo, cropped from https://ploofy.ai/assets/seo/v20261101/logo-800.png |

## API key provider logos (`api-keys/`)

Byte-identical copies of the DwemerDistro launcher's API Keys page logos
(`src/DwemerDistro.Launcher.Wpf/Assets/`, launcher commit `00d9753`), renamed to
the shared-key provider id. Each logo belongs to its service and is shown only
to identify that service next to its key.

| File | Launcher asset |
| --- | --- |
| `<provider>.png` | `apikey-<provider>.png`, with `_` written as `-` (for example `nano_gpt.png` from `apikey-nano-gpt.png`) |
| `ploofy.png` | `ploofy-icon.png` |
