# Sulyap Talâ branding

The brand is the default look. Values you have saved in the admin panel win over these defaults.

## Files

All files are in `resources/img/brand/`, which is included in the release package. `assets/` is not packaged, so brand files must not live there.

| File | Source | Change made |
|---|---|---|
| `logo.png` | `1000015307.jpg` | Black screenshot bars and extra white margin cropped off |
| `banner.png` | `1000015309.jpg` | Black screenshot bars cropped off |
| `icon-*.png` | `1000015307.jpg` | Cropped to a square and scaled down |
| `background.svg` | – | Plain cream |

The logo has a white background. The start page hides it on cream with a CSS blend; the file itself is not changed. A transparent PNG can replace `logo.png` under the same name.

## Colours

Sampled from the artwork:

| Colour | Value | Used for |
|---|---|---|
| Espresso brown | `#4c371c` | Buttons, borders, text |
| Forest green | `#3c4c03` | Countdown, highlights, admin panel |
| Cream | `#efe8d3` | Background, loading and gallery screens |
| Off-white | `#faf6ec` | Button text, boxes |

## Idle screen

The screensaver is on by default and shows the whole banner after 3 minutes. The opening hours (Tuesday – Sunday, 12PM – 7PM) are part of the banner picture. If they change, replace the picture.

## Christmas strips

The red and navy strip templates are not included yet because the artwork file is missing. Each strip needs a PNG export with transparent photo windows and no phone status bar.
