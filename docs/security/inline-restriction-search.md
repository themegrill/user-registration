# Partly restricted content and search

`[urcr_restrict]` hides part of a page when the page is displayed. It does not
hide that text from search: the site search and the REST API search still match
the words inside the shortcode, so a visitor can learn whether a word appears
there, though not read it. WordPress treats other content hiding shortcodes the
same way.

Whole-post restrictions are different. A post restricted by a content access
rule is left out of search results for people who cannot open it.

If the words themselves must stay private, restrict the whole post with a
content access rule instead of wrapping part of it in the shortcode.
