# Strip designs

A strip design is your own artwork, for example from Canva, with places for 1 to 6 photos. It is either a 2x6 inch strip, which is printed twice on each sheet, or a whole 4x6 inch sheet with two strips side by side, which may look different.

## On the Strip Designs page

Open the admin panel and choose **Strip Designs** in the menu, or **Open Strip Designs** in the **Strips and collages** section.

1. Download your design from Canva as PNG or JPG: 600 x 1800 px for one strip, or 1200 x 1800 px for a sheet with two strips. Larger pictures of the same shape work too. A poster or photo that only shows strips is refused.
2. Choose **Upload picture or design**, or drag the file onto the page. If the picture has see-through areas or empty photo frames of Canva, the boxes for the photos are already there. For the frames, tap **Make them see-through**. Then you can save.
3. If nothing was found, the page says why. Tap the number of photos. Drag the boxes to their places and pull the white dots to change the size. You can also type the numbers, or use the arrow keys.
4. Tap a box to choose its photo number. If another box of the same strip has this number, the two swap. Below, set the zoom, position, rotation, and filter of the photo, or drag the photo itself after tapping **Move photo**. Boxes are white with a large number while you edit. Choose another color under **Photo boxes**, or tap **Sample photos** above the design to see photos in them.
5. On a sheet, the boxes of the two strips are linked: size, height on the strip, photo number, and photo settings change on both. Only the distance from the left belongs to each box alone. Tap **Linked** to free one box, or turn off **Change both strips together** for all.
6. **Finished picture** shows what the booth prints, with sample photos. **Test print** sends one sheet to the printer of this computer. It does not count as a print of a guest, but as one sheet in the paper counter and the daily summary. A canceled test print counts too, because the booth cannot see that. Then correct the number in the staff panel. The frame, text, and QR code from the print settings are not on it.
7. **Save**, then reload the booth.

**Guides** shows where the printer cuts and the safe zone. Keep text and faces inside. The guides are never printed.

Under **Template**, choose whether the template or the photos are in front. **Cut out holes** makes see-through holes in a template without them, for example with round corners. The imported picture is kept, so you can always go back to it. If you move a box later, cut the holes again. **Advanced** has a print correction only for this design. For all designs, use [Print alignment](windows-booth.md#print-alignment).

Under **Guests**, turn the design on or off, and put designs with different numbers of photos into one group. Guests then choose, for example, 3 or 4 photos.

If the server stops, the login ends, or the browser is closed, your unsaved work stays in this browser. The page offers it the next time you open it.

A deleted design stays in `private/strips/.deleted` for 30 days. To bring it back, move its folder to `private/strips/` and remove the numbers and letters before its ID from the name. The old version of a design that you replaced with a design file or with **Replace picture** is there, too. To bring that back, delete the new one first.

## Make a design from blank

The **Template Editor** makes a design in the booth, without Canva and without the internet. Open **Template Editor** in the menu of the admin panel. **Create from blank** on the **Strip Designs** page opens it, too. Designs that you made here are listed first. Tap one to change it.

1. Choose the paper and the number of photos. A **strip** is printed twice on each sheet. With **two different strips**, you design the whole sheet, and the printer cuts it in the middle. A **whole 4 x 6 print**, upright or sideways, is not cut. It needs [a second printer in Windows](windows-booth.md#whole-4x6-prints-without-a-cut).
2. Add items on the left: photo boxes, pictures, the logo, text, the date, rectangles, circles, and QR codes. The QR code always opens the link that you type. It is not the code for the download.
3. Tap an item to move it, pull the squares to change its size, and pull the round handle to turn it. The settings of the item are on the right. Photo boxes are white with the number of their photo. Tap beside the design to choose another color for them under **Photo boxes**. It is only for you and never printed. To see the zoom or the filter of a photo, turn on **Sample photos** below the design.
4. **Preview** shows what the booth prints. From there, you can send a **Test print**.
5. Give the design a name, turn on **Guests can choose it**, tap **Save**, and reload the booth. To choose this setting, first tap beside the design, so no item is selected.

**Layers** on the left lists all items. The first one is in front. Drag a layer by its dots, or use the arrows above the list. The eye hides an item, also on the print. The lock keeps it from being moved by accident.

- Photo boxes with the same number show the same photo. Photos lie on each other by their number, and the date is always in front.
- For a picture as background, add a picture, make it as large as the design, and put its layer at the bottom.
- **Snap** helps to line things up. Hold **Alt** to move freely. **Ctrl+Z** undoes a step, **Ctrl+D** duplicates an item, and the arrow keys move it.
- Your own fonts need a license that allows prints for customers. They are kept in `private/fonts`. On another booth, add the font there too before you change the text.
- For a whole 4x6 print from Canva, start with **Empty** under **Whole 4 x 6 print**, add your picture (1200 x 1800 or 1800 x 1200 px), put it at the bottom, and add the photo boxes. The older versions of the booth before 1.8.0 cannot use whole prints.
- Only designs from this editor can be opened in it. **Edit** opens the right editor for each design.

## Folders for guests

With many designs, let guests choose a folder first, for example **Plain**, **Summer**, or **Christmas**, and then a strip in it. On **Strip Designs**, the folders are above the designs.

1. Tap **Make folders for me**. It makes **Plain** with your own designs, and one folder for each season of the app. You can change all of them. Or tap **New folder** and type a name.
2. Choose the **Folder** on the card of each design. A design can be in one folder. The versions of a seasonal design with 3 and 4 photos move together.
3. Sort the folders with the arrows. Guests see them in this order.
4. Reload the booth.

- A folder is hidden while guests can choose none of its designs today, for example outside of its dates. So **Christmas** comes and goes with its dates.
- Designs without a folder are under **More strips**. A new design and a copy have no folder at first.
- Guests only see folders if there are at least two to choose from. **More strips** counts, too. Otherwise, they see the designs at once, as before. The line below the folders says what guests see today.
- **Delete** only removes the folder. Its designs stay.
- During an event, guests see the folders of the designs that you chose for the event.

The folders are in `private/strips/folders.json`. **Update Booth** keeps this file, and **Backup Booth** copies it. If it is damaged, guests see all designs together.

## Download, change, and upload

**Download** on each design offers two files. For the seasonal designs, it offers both for the versions with 3 and 4 photos.

| Choice | File | Use |
| --- | --- | --- |
| **Design file** | `strip-<id>.zip` with `strip.json` and the picture | Keep it, or upload it again here or on another booth |
| **Picture only** | `strip-<id>.png` or `.jpg` | Change it in Canva or another program |

To change the picture of a design in Canva:

1. Download it with **Picture only**. For a seasonal design, make a **Copy** first, because the ones of the app stay as they are.
2. In Canva, make a design with a custom size of 600 x 1800 px, or 1200 x 1800 px for a sheet. Upload the picture there, let it fill the page, and change it. Leave the places of the photos free. Download it as PNG.
3. Choose **Replace picture** on your design. The page shows the strip before and after. The places of the photos, the dates, and the switch stay, and the old picture is used until you confirm. The new one must be a strip for a strip, and a sheet for a sheet.

Canva keeps see-through areas only with **Transparent background** in its download window, which needs a paid plan, such as Canva Pro ([Canva help](https://www.canva.com/help/transparent-background/)). Without them, the design works too: the booth then puts the photos on top of the picture and says so. Only parts that should cover a photo, such as stickers over its edge, are hidden then.

To upload a design file, choose **Upload picture or design**, or drag the ZIP onto the page:

- The page shows the finished strip first. Nothing changes until you confirm.
- If you already have this design, choose between replacing it and adding the new one under another name. A seasonal design is always added as your own design. If you upload its versions with 3 and 4 photos, they come together on one card for guests.
- An uploaded design is off until you turn it on, also when it replaces one that was on.
- Strips that guests have already started keep the old design.

You can also change the picture inside the ZIP:

- The ZIP may only have `strip.json` and the picture that it names. One folder around both is fine, and `__MACOSX`, `.DS_Store`, and `Thumbs.db` are ignored. Everything else is refused, and the page names the file.
- File names have only `a-z`, `0-9`, `-`, `_`, and `.`.
- The ending must fit the picture. Renaming a JPG to `.png` does not work.
- The booth saves the picture again as a PNG, without anything hidden in the file.
- A ZIP can have up to 64 MB, and a picture in it up to 40 MB. A lower limit of PHP counts first.
- A design from a newer version of the app needs an update of the booth first. For a booth with version 1.3.0 or older, choose **For a booth with version 1.3.0 or older** under **Download**. The links and the print correction are not in this file.

## Date on the strip

Open a design, choose **Date**, and turn on **Show the date**. The date gets a calm place beside the photos, and you can change it:

- Drag it, pull its two white dots, use the arrow keys, or type the numbers. The text is as large as its box allows. The box can be 24 to 200 px high.
- **Format:** `December 28, 2026`, `12.28.2026`, or `28 Dec 2026`. Month names are always English.
- **Font, alignment, and color:** choose a brand color or your own. In Chrome and Edge, **Pipette** takes a color from the artwork.
- On a sheet with **Same date on both strips**, both strips get the same date. Otherwise, choose **Left strip** or **Right strip** first.

The printed date is the day of the first photo, in the time zone under **Timezone** in the settings. It stays the same when guests take the last photo after midnight, choose a filter later, or print again. Finished strips from before do not get a date.

The seasonal designs have no date. Make a **Copy** and add it there. The cards of the guest menu do not show the date.

If the date cannot be drawn, for example because a font file is missing, the strip comes without it, and the reason is in the log.

## Seasonal designs

The app comes with nine designs, each with 3 or 4 photos: three for Christmas, three for Halloween, and three for summer. They are under **Seasonal** on the **Strip Designs** page, and all are off at first.

1. Turn on the switch of a season, or only the switches of the designs that you like. **3 photos** and **4 photos** are separate switches, and guests see both on one card.
2. Reload the booth.

Guests then see these designs only on their days, every year:

| Season | Days |
| --- | --- |
| Christmas | 16 November to 6 January |
| Halloween | 1 October to 2 November |
| Summer | 1 March to 31 May |

Good to know:

- You can leave all seasons on. Each one appears and goes away by itself at midnight, in the time zone under **Timezone** in the settings. The booth does not need a restart for that.
- Your own designs stay in the menu next to the seasonal ones. The line at the top of the page says how many designs guests see today. The menu appears from two designs on.
- To change the days, choose **Dates** on a design or **Dates for all** on a season. **All year** offers it every day. Your own designs have **Dates**, too.
- Seasonal designs cannot be edited or deleted. **Copy** makes own designs from them, one for 3 and one for 4 photos, which are off at first.
- Updates bring new versions of the seasonal designs, but keep your switches and dates in `private/strips/seasonal.json`. If this file is missing or damaged, all seasonal designs are off.
- If an own design has the same ID as a seasonal one, the booth uses yours.

The artwork of the seasonal designs is in `assets/strips/` in the source code, as SVG files. `node assets/strips/render.cjs` draws the pictures in `resources/strips/` again.

## By hand

You can also add a design as a folder:

1. Create the folder `private/strips/<id>/`, for example `private/strips/holidays/`. Use only `a-z`, `0-9`, and `-`. On the Windows booth, `private` is in `C:\Apache24\htdocs`.
2. Save the artwork there as `template.png`: 600 x 1800 px for a strip, or 1200 x 1800 px for a sheet.
3. Create `strip.json` in the same folder. The `id` must be the same as the folder name:

```json
{
  "schemaVersion": 2,
  "id": "holidays",
  "name": "Happy Holidays",
  "shotCount": 2,
  "sheetMode": "two-up-sheet",
  "renderLayer": "underlay",
  "canvas": { "width": 1200, "height": 1800 },
  "templateImage": "template.png",
  "slots": [
    { "index": 1, "x": 60, "y": 60, "w": 480, "h": 700, "fit": "cover" },
    { "index": 2, "x": 60, "y": 800, "w": 480, "h": 700, "fit": "cover" },
    { "index": 1, "x": 660, "y": 60, "w": 480, "h": 700, "fit": "cover" },
    { "index": 2, "x": 660, "y": 800, "w": 480, "h": 700, "fit": "cover", "filter": "grayscale" }
  ]
}
```

| Field | Use |
| --- | --- |
| `sheetMode` and `canvas` | `single-strip` with 600 x 1800, or `two-up-sheet` with 1200 x 1800 |
| `renderLayer` | `overlay` puts the artwork on top of the photos. It must be a PNG that is transparent where the photos show. `underlay` puts the photos on top of the artwork. It can be a PNG or JPG without holes. |
| `index` | Number of the photo. Use the same number in both halves of a sheet to show the photo on both strips. |
| `x`, `y`, `w`, `h` | Top left corner and size of the place in pixels. On a sheet, no place may cross the middle, where the printer cuts. |
| `fit` | `cover` fills the place and crops the edges. `contain` shows the whole photo on white. |

To offer a design only on some days of each year, add `season` with the first and last day as month and day. Both days count, and it can go past New Year:

```json
  "season": { "from": "11-16", "to": "01-06" },
```

To print the date, add `dates` with one entry for a strip, or up to two for a sheet:

```json
  "dates": [{ "x": 60, "y": 1700, "w": 480, "h": 48, "font": "dosis", "color": "#4c371c", "align": "center", "format": "long" }],
```

`font` is `dosis` or `script`, `align` is `left`, `center`, or `right`, and `format` is `long`, `short`, or `day`. All fields are needed. The box for the date must be at least 100 px wide and 24 to 200 px high.

Each place can also have these settings:

| Field | Use |
| --- | --- |
| `zoom` | 1 to 4. Enlarges the photo inside its place. |
| `panX`, `panY` | -100 to 100. Shows more of the left or upper (-100) or of the right or lower edge (100). It has no effect in a direction where nothing is cut off. |
| `rotation` | -180 to 180 degrees clockwise. `panX` and `panY` follow the photo, not the place. |
| `flip` | `horizontal`, `vertical`, or `both` |
| `filter` | A filter of the app, for example `grayscale`, `sepia-dark`, or `plain`. This place keeps it when guests choose another filter. |

[Booth workflow](https://github.com/karmapolice13/photobooth/blob/dev/docs/workflow.md#contract-strip-design) lists all fields and limits. Designs with `"schemaVersion": 1` still work and look as before.

Then check it:

- Open **Collage test** from the test menu to see the strip with sample photos. With several designs, add `?design=holidays` to the address.
- Reload the booth. New strips use the design. A strip that guests have already started keeps the old one.

## What guests see

With more than one design, **Tap to start** and **Retake** open a menu with one card per design. Each card shows the artwork with numbered sample areas, the name, and the number of photos. The menu goes back to the start with **X**, or by itself after `collage.idle_timeout`.

To offer the same look with different numbers of photos, give these designs the same `group` and another `shotCount`, for example `classic-3` and `classic-4`:

```json
  "group": "classic",
```

They share one card, such as **3 or 4 photos**, and guests then choose the number. The card shows the name and artwork of the design with the fewest photos. If all your designs are in one group, guests only choose the number.

Good to know:

- Up to 6 cards fit on a landscape screen. With more, guests swipe or tap the arrow.
- Long names are cut after two lines.
- A key or remote button also opens the menu, but guests have to choose on the screen, with a keyboard, or with the rotary encoder. A booth with only a buzzer needs a touchscreen for more than one design.
- With exactly one design, every strip uses it instead of the collage layout. Without a valid design, the booth uses the collage layout from the admin panel.
- A design with a mistake is left out, and the reason is in the log of the debug panel. To turn a design off, add `"enabled": false`.
- The collage settings for frame, background, placeholder, polaroid effect, and text do not change a design. Filters and flipping still apply. Rotation applies in steps of 90 degrees.
- For a sheet with two strips, the settings under **Print** for frame, QR code, and text apply once to the whole sheet, not to each strip.
- Blur, pixelate, and similar filters work on the photo in its printed size. In designs with version 1, they work on the large photo and look weaker.
- Updates keep `private`.
