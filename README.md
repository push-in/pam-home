<div align="center">

# PAM Home

### A smart home written in PHP, running on PAM.

![Status: experimental](https://img.shields.io/badge/status-experimental-orange)
[![PHP 8.5+](https://img.shields.io/badge/PHP-8.5%2B-777BB4?logo=php&logoColor=white)](https://github.com/push-in/pam)
[![PAM Runtime](https://img.shields.io/badge/runtime-PAM-20C997)](https://github.com/push-in/pam)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-home/ci.yml?branch=main&label=CI)](https://github.com/push-in/pam-home/actions)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue)](LICENSE)

**Automations · Telegram alerts with photos and buttons · talk to the house (text or voice) · live dashboard · Zigbee**

</div>

<p align="center">
  <img src="docs/dashboard.gif" alt="Live dashboard: the front door is unlocked after dark and the entrance light turns on, water is detected and the valves close, vacation mode arms the alarm" width="860">
</p>

This is a showcase: it shows what one PAM process can run. It is **experimental**. The house is
[Home Assistant](https://www.home-assistant.io)'s demo, with 120+ simulated devices. Plug in a Zigbee adapter and it
controls real ones.

Nothing here is a new library. The automations are a [Stewart](https://github.com/stewart-php/stewart) project, the
Telegram side is [`pushinbr/pam-telegram`](https://github.com/push-in/pam-telegram), the assistant is the official
Anthropic PHP SDK, and the dashboard uses [amphp](https://amphp.org). PAM runs them all in one event loop.

## What it does

| Automation | When | Does |
| --- | --- | --- |
| `night-guard` | a door is unlocked after sunset | turns the entrance light on and sends a camera photo with *🔒 Lock it* / *👍 It was me* |
| `leak-guard` | the basement floor gets wet | closes every open water valve at once, then reports |
| `power-watch` | the house uses more than 3 000 W for 2 min | warns, with a button to switch the AC off |
| `good-night` | every day at 23:30 | lights off, doors locked, windows closed, one-line report |
| `vacation-mode` | a **Vacation mode** switch it creates in Home Assistant | arms the alarm, locks up, switches lights on and off after dark so the house looks occupied, and reports any door or movement with a photo |
| `telegram-bot` | you write to the bot | `/home` panel, `/status`, `/camera`, the alert buttons, and plain requests by text or voice |
| `dashboard` | you open http://127.0.0.1:8099 | every device, alerts and the camera, updated live |
| `zigbee-remote` | a Zigbee button is pressed | press: living room lights; double: all lights off; hold: doorbell with a photo |
| `washer-done` | a Zigbee plug under the washing machine goes idle | "🧺 The washing machine is done." |

<p align="center">
  <img src="docs/telegram.svg" alt="Illustration of the Telegram chat: an alert with a camera photo and buttons, a voice note turned into actions, and a confirmation button before opening the garage" width="560">
</p>

### Talking to the house

With `ANTHROPIC_API_KEY` set, the bot passes any message that is not a command to Claude (`claude-opus-5-5`). It also
passes voice notes, transcribed by Whisper on your GPU. Claude sees the devices through two tools, `list_devices` and
`control_device`, and acts:

> "turn off the living room and lock the doors" → *Living room lights are off and 3 doors are locked.*

Claude can never directly do anything that lets someone in, such as unlocking a door or opening the garage or the gate.
It comes back as a ✅ button that only the owner can tap.

## Run it

You need Docker. For voice notes you also need an NVIDIA GPU.

```bash
git clone https://github.com/push-in/pam-home && cd pam-home
cp .env.example .env        # optional: Telegram bot, Anthropic key
docker compose up -d
```

- **Dashboard:** http://127.0.0.1:8099
- **Home Assistant:** http://127.0.0.1:8123. The login is created on the first start; read it with
  `docker compose exec stewart cat /data/ha-login.txt`.

The first start does the Home Assistant setup for you (`stewart/bin/setup.php`):

- It creates the owner account and a separate administrator account for Stewart, so Stewart can tell its own actions
  from yours.
- It creates a token for Stewart.
- It installs the Stewart integration, which adds the *Vacation mode* switch.

Try it in Home Assistant: open *Developer tools → Actions* and unlock `lock.front_door` after sunset. Or set
`binary_sensor.basement_floor_wet` to `on` in *Developer tools → States* and watch the dashboard.

### Telegram

1. Create a bot with [@BotFather](https://t.me/BotFather) and put the token in `.env` as `TELEGRAM_BOT_TOKEN`.
2. Put your own chat id in `TELEGRAM_CHAT_ID`. You can get it from [@userinfobot](https://t.me/userinfobot). The bot
   ignores everyone else.
3. Run `docker compose up -d` again and send `/start` to the bot.

### Voice notes (GPU)

```bash
echo 'WHISPER_URL=http://whisper:9000' >> .env
docker compose --profile voice up -d
```

### Real Zigbee devices

You need a USB Zigbee adapter (Sonoff, SLZB…). [Zigbee2MQTT](https://www.zigbee2mqtt.io) runs it, and Stewart reads
the devices straight from MQTT.

```bash
cat >> .env <<'ENV'
STEWART_MQTT__URL=mqtt://mosquitto:1883
STEWART_APPS__ZIGBEE_REMOTE__ENABLED=true
STEWART_APPS__WASHER_DONE__ENABLED=true
ZIGBEE_ADAPTER=/dev/ttyUSB0
ENV
docker compose --profile zigbee up -d      # pair devices at http://127.0.0.1:8080
```

No adapter? `--profile mqtt` starts only Mosquitto. You can then play a button by hand:

```bash
docker compose exec mosquitto mosquitto_pub -t zigbee2mqtt/living_room_button -m '{"action":"single"}'
```

### Without Docker

Install [PAM](https://github.com/push-in/pam), then:

```bash
cd stewart
pam composer install
STEWART_HOME_ASSISTANT__URL=ws://127.0.0.1:8123/api/websocket \
STEWART_HOME_ASSISTANT__TOKEN=<a long-lived token> STEWART_CONTROL__TOKEN=$(openssl rand -hex 16) \
pam vendor/bin/stewart run
```

## How it fits together

```text
                      ┌───────────────────────── one PAM process tree ─────────────────────────┐
 Telegram  ◀────────▶ │ telegram-bot ── HomeAgent (Claude) ── HomeTools                         │
 browser   ◀── SSE ── │ dashboard (amphp/http-server)                                           │
                      │ night-guard · leak-guard · power-watch · good-night · vacation-mode     │
                      │ zigbee-remote · washer-done           Stewart runtime (amphp, Revolt)   │
                      └──────────────┬──────────────────────────────────────┬──────────────────┘
                                     │ WebSocket                            │ MQTT
                              Home Assistant (demo house)        Mosquitto ── Zigbee2MQTT ── devices
```

- [`stewart/apps/`](stewart/apps): one class per automation.
- [`stewart/apps/Support/`](stewart/apps/Support): the small adapters that connect the pieces:
  - `AmpTelegramTransport` runs pam-telegram over amphp's HTTP client, so a Bot API call suspends a fiber instead of
    blocking the worker.
  - `AmpHttpDiscovery` does the same for the Anthropic SDK.
- [`stewart/stewart.yaml`](stewart/stewart.yaml): which automations run, and their options.

## Measurements

These are measured on this machine with the same project, the same Home Assistant and the same automations, on PAM
v2.2.27 and on Stewart's official image (stock PHP 8.5.13 with `ext-ev` and OPcache). Each runtime ran twice and
measured 20 reactions per run. The reaction is the time from a door being unlocked to the entrance light turning on,
taken from Home Assistant's own event times.

| | PAM | Stock PHP 8.5 |
| --- | --- | --- |
| Start to automations ready | 0.64–0.69 s | 0.50–0.70 s |
| Reaction, median / p95 | 2 ms / 4–5 ms | 2 ms / 4–5 ms |
| Worker memory (Stewart's report) | 60–62 MB | 44 MB |
| Container memory | 76–79 MiB | 67–70 MiB |

Stewart runs unchanged on PAM and reacts just as fast. PAM uses about 10 MB more per process. It also installs as one
binary, with no PHP build or extensions to set up.

## Tests

```bash
cd stewart
pam vendor/bin/phpunit
pam vendor/bin/phpstan analyse --memory-limit=1G
```

The automations are tested with Stewart's harness, which provides a fake Home Assistant, a virtual clock and recorded
MQTT. The 2-minute power rule, the 23:30 routine and the washing machine timer run in milliseconds. The Claude loop is
tested against recorded API answers: it checks that thinking blocks go back unchanged and that unlocking waits for the
button. No key is needed.

## Safety

- The bot answers only `TELEGRAM_CHAT_ID`.
- Unlocking and opening doors, the garage and the gate always need a tap from the owner, whether Claude asks or you tap
  the `/home` panel. That covers every lock, covers Home Assistant classes as `door`, `garage` or `gate`, and covers
  and switches whose `entity_id` names a door, garage or gate (`garage`, `gate`, `door`, `portao`, `porta`). A gate on
  a relay with another name goes in `CONFIRM_ENTITIES` in `.env`, for example `CONFIRM_ENTITIES=switch.shelly_relay_1`.
- The dashboard is read-only and listens only on `127.0.0.1`. Ports are bound to localhost in `compose.yaml`. It
  answers only requests for `127.0.0.1`, `localhost` or `[::1]` and sends 421 to any other `Host`, so a web page that
  points its own name at your machine (DNS rebinding) cannot read the camera or the house. To open it by another name,
  such as a reverse proxy or a LAN name, list it in the `dashboard` options in `stewart/stewart.yaml`
  (`allowedHosts: [home.example.com, pam-home.lan:8099]`).
- The Home Assistant integration that `ha-init` downloads is checked against a pinned SHA-256 before it is unpacked. To
  use another `STEWART_INTEGRATION_VERSION`, also set `STEWART_INTEGRATION_SHA256` to the `sha256sum` of its
  `stewart.zip`.
- Tokens live in `.env` and in the `pam-home-data` volume (mode `0600`), never in Git.

## Evaluated packages

| Need | Chosen | Why |
| --- | --- | --- |
| Home automation core | Home Assistant | 2 000+ integrations, Matter, Zigbee, mobile app; it runs beside PAM, not inside it |
| Automations in PHP | Stewart (MIT) | maintained, typed, with a test harness, and it runs on PAM unchanged |
| Zigbee | Zigbee2MQTT + Mosquitto | the standard; GPL-3.0, so it runs as its own container |
| Telegram | pushinbr/pam-telegram | already in the PAM ecosystem; amphp transport added here as a thin adapter |
| HTTP, server, SSE | amphp/http-client, http-server | already used by Stewart, so nothing new in the event loop |
| Claude | anthropic-ai/sdk | the official SDK |
| Speech to text | openai-whisper-asr-webservice | ready-made Whisper on the GPU behind HTTP |

Also evaluated: php-mqtt/client and Jeedom (PHP home automation, GPL-2.0). Stewart's own MQTT client and Home
Assistant cover the same ground.

## License

[Apache License 2.0](LICENSE). See [NOTICE](NOTICE) for the projects this builds on.
