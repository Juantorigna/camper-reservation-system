# build/ — how the public pages get their CSS and fonts

This folder is **never uploaded to the server**. It only produces the files in `main/assets/`, which are uploaded.

## Why it exists

The pages used to load two things from other companies' servers:

| Before | Problem | Now |
|---|---|---|
| `<script src="https://cdn.tailwindcss.com">` | Every visitor's browser contacted tailwindcss.com (their IP address is personal data), and Tailwind says this script is for prototyping, not production. | `main/assets/tailwind.css`, compiled once, 13 KB. |
| Google Fonts `<link>` | Same: the browser contacted Google. | `main/assets/fonts.css` + `main/assets/fonts/*.woff2`, served by your own server. |

## What "compiling" Tailwind means

Tailwind is a library of thousands of ready-made classes (`p-4`, `rounded-xl`, `text-gray-700`...).
The CDN script shipped **all of them** to the browser and worked out at page-load time which ones the page used.
The compiler does that work **once, on your computer**: it reads `new_one3.html`, finds every class name in it, and writes a CSS file containing only those rules.

```
new_one3.html ──(tailwind.config.js says: read this file)──► tailwindcss CLI ──► main/assets/tailwind.css
```

## When to rebuild

Run the build **whenever you add or change a Tailwind class in `new_one3.html`**, then upload `main/assets/tailwind.css` together with the page.
If you forget, the new class simply has no style (the page does not break, the element just looks unstyled).

Rules that keep the compiler able to see your classes:

- Write each class list as one complete string: `'px-4 py-2 border'`. This works.
- Never build a class from pieces: `'text-' + colour`. The compiler reads the file as plain text and cannot run your JavaScript, so it never sees `text-red-500`.
- A new page that uses Tailwind must be added to `content` in `tailwind.config.js`.

## How to run it

Needs Node.js (any current version) once on your computer:

```bash
cd build
npm install      # first time only: downloads Tailwind and the font files into build/node_modules (not committed)
npm run build    # rewrites main/assets/tailwind.css, main/assets/fonts.css and main/assets/fonts/
```

## Files

| File | Role |
|---|---|
| `package.json` / `package-lock.json` | Pins exact versions (Tailwind 3.4.17, fonts from the `@fontsource` packages) so a rebuild next year gives the same result. |
| `tailwind.config.js` | Which files the compiler reads to find class names. |
| `input.css` | The three Tailwind layers the compiler fills in. |
| `build-fonts.js` | Copies the font files we use and writes `fonts.css`. |

## Fonts: what is included and why

Playfair Display 400/600/700 and Source Sans 3 300/400/500/600 — exactly what the pages asked Google for.
Each weight comes in two files, `latin` (Italian, French, German, Spanish, English) and `latin-ext` (other European names).
`unicode-range` in `fonts.css` makes the browser download a file only when the page contains characters from it, so normally only the `latin` files are fetched.
Both families are under the SIL Open Font License, which allows self-hosting; the licence texts are copied into `main/assets/fonts/`.

## Deploying

Upload the whole `main/assets/` folder, including `web.config`. That file tells IIS how to serve `.woff2` files;
without it, older IIS versions answer 404.3 and the fonts silently fall back to the browser's default.
