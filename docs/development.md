# Development

How to run and build the booth on a PC for development. For the booth itself, see the [user manual](instructions.md) and [install and update the booth](../resources/windows/README.md).

## Requirements

- PHP 8.4 or newer, Node.js 20.15 or newer, and npm 10.7 or newer
- For the setup on your own PC: `npm install` and `php bin/composer install`, then `npm run build:gulp`
- The build makes the scripts and styles small, except the one of Tailwind for the admin panel. For files that are easy to read in the browser, set `READABLE=1`: `READABLE=1 npm run build:gulp`, or in the Command Prompt of Windows `set READABLE=1` first. Without it, the next build is small again.

## Docker

`docker compose up --build` starts the booth with everything it needs.

## DDEV

[DDEV](https://ddev.readthedocs.io/en/stable/) is another way with Docker, without PHP and Node.js on your PC.

1. Install DDEV and Docker, then run `ddev start` in this folder. The first start installs the packages and builds the booth. `ddev build` builds it again.
2. Open <http://photobooth.ddev.site:9080>, or <https://photobooth.ddev.site:9443>.
3. Use the tools: `ddev composer <cmd>` for PHP, `ddev npm <cmd>` for JavaScript, `ddev qa` for the PHP checks, and `ddev pre-commit` for ESLint, the full build, and the PHP checks.
4. The watcher for JavaScript and styles starts by itself. Start it by hand with `ddev npm run watch:gulp`, or `watch:lint` for the linter. The helper for GET requests uses port 9100, and `ddev getserver` restarts it.

## Security

The booth is not made for the internet. Never make it reachable from outside. It belongs on its own PC, or in a network that you trust.

## Where it comes from

This booth is based on [Photobooth](https://github.com/PhotoboothProject/photobooth), started by [Andre Rinas](https://github.com/andreknieriem/photobooth) and continued by Andreas Blaesius and [many contributors](https://github.com/PhotoboothProject/photobooth/graphs/contributors). It has the [MIT license](../LICENSE). The parts from others have [their own licenses](../LICENSE_NOTICE).
