// Tailwind decides which CSS to generate by READING these files as plain text and
// collecting every word that looks like a class name (p-4, text-sm, min-w-[120px]...).
// Any class that appears in them is generated; any class that does not, is not.
//
// IMPORTANT: if you add a page that uses Tailwind classes, add it here.
// Class names built at runtime from pieces ('text-' + colour) are NOT seen:
// always write them as one complete string, as new_one3.html does today.
module.exports = {
  content: ['../main/new_one3.html'],
  theme: { extend: {} },
  plugins: [],
};
