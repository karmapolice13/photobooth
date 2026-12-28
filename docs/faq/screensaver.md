# Screensaver function

The screensaver keeps the start screen fresh and prevents burn‑in when guests are idle. Configure it in the Admin Panel under **General → Screensaver**.

## What it can show

- **Image**: Display a single image. Use `Screensaver image path`.
- **Video**: Loop a single video. Use `Screensaver video path`.
- **Folder**: Cycle through images in the configured folder. Set **Folder path** to a directory relative to the Photobooth root, for example `private/screensavers/` (the default) or `private/event/screensavers/`. Supported: `.jpg`, `.jpeg`, `.png`, `.gif`. Backslashes and the full path also work.
- **Gallery**: Cycle through gallery photos guests already took; falls back to the image path if the gallery is empty.

## Add pictures and videos

1. Open **General** in the admin panel and choose **Open Photobooth files uploader**.
2. Choose the folder **screensavers**, select your pictures or MP4 videos, and click **Upload**.
3. Reload the admin panel. The files are now in the picture and video choosers.

Spaces and special characters in the names are replaced, so `photo (1).jpg` becomes `photo_1.jpg`. The page checks the size and the number of the files before it sends them, and lists every file that was not saved with the reason.

If the folder is missing or has no pictures, guests keep seeing the start page, and the screensaver starts by itself once there are pictures. **Open preview** in the **Screensaver** section tells you when the folder is empty and how to add pictures. The preview uses the saved settings, so save first.

## Text overlay and styling

- Optional **Screensaver text** shows on top of the media.
- Choose **Text position** (`top`, `bottom`, `center`) to avoid covering key visuals.
- Adjust **Text backdrop color** and **Backdrop opacity** (0 = fully transparent, 1 = solid) if the text needs contrast; set opacity to `0` to turn the backdrop off.
- Use **Text color** and **Custom font file** for branding; upload fonts into `private/fonts/` and select them from the picker.
- In Gallery mode the overlay alternates between your text and event text to avoid screen burn.

## Timing

- **Timeout before screensaver**: minutes of no interaction before it starts. Set to `0` to keep the screensaver off even if enabled.
- **Slide change interval**: minutes between media switches in Folder or Gallery mode (minimum `1`). Has no effect for single image/video modes.
- Any click or touch hides the screensaver and resets the timer.
