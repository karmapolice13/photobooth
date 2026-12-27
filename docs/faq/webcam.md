# Webcam recovery

This applies when **Preview mode** is set to *from device cam*. With **Capture screenshot** turned on, the webcam also takes the photos, so guests see a message when it fails. With it turned off, another camera takes the photos and the preview recovers silently.

## Messages

| Message | Meaning | What happens |
|---|---|---|
| Not connected | No camera was found or it was unplugged | Continues by itself once it is back |
| Used by another program | Another program, such as Teams or the Windows Camera app, holds the camera | Tries again by itself |
| Stopped responding | The camera sent no picture for 6 seconds | Restarts the camera |
| Asleep or switched off | The camera sends a picture that does not change at all. Only checked with **Pause while the camera sends a still picture**. | Continues by itself once the picture moves again |
| Could not be started | Any other camera error | Tries again by itself |
| Blocked in the browser | The camera permission was denied | Allow it, then press **Try again** |
| Only works over https or localhost | The page was opened over plain `http` from another device | Open it over `https` or on the booth itself |

A photo is only taken while the camera delivers live pictures. When it comes back, the countdown starts again and the photos already taken for a collage are kept. If a single photo waited longer than a minute, or a collage longer than its idle timeout, the booth returns to the start page instead.

For a DSLR used as a webcam, see [Windows booth](windows-booth.md).

## Choosing a camera

Open `/test/preview.php` in the browser of the booth, start the preview once, and pick the camera. The choice is stored in that browser. If the chosen camera is missing, Photobooth uses another one until the next shot after it is back.

## Allowing the camera permanently on Windows

A kiosk should never show the permission question to guests. Open the booth address once and allow the camera, or set the `VideoCaptureAllowedUrls` policy of Chrome or Edge to the booth address, for example `http://localhost`.

Also check **Windows Settings → Privacy & security → Camera**: desktop apps need camera access.
