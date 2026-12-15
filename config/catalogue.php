<?php

/*
 * How far a shop or Kheengz may arrange products (D53). Nothing in the code is fixed to these numbers: raise one here
 * (or in the server's environment) and the website, the app and the API follow. They exist only so a mistake cannot
 * build a tree that buyers have to dig through endlessly.
 */
return [
    // Kheengz's own categories: Groceries › Drinks › Sodas › ... (Jumia goes 7 deep).
    'max_category_depth' => (int) env('CATALOGUE_MAX_CATEGORY_DEPTH', 10),

    // A shop's own sections: Audio › Earphones › Wireless.
    'max_section_depth' => (int) env('CATALOGUE_MAX_SECTION_DEPTH', 5),

    // A shop's sections at every level together.
    'max_sections_per_shop' => (int) env('CATALOGUE_MAX_SECTIONS_PER_SHOP', 300),
];
