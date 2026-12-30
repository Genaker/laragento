{{-- the ready blocks of the editor, for the page of a post and for the editor itself. The editor keeps only the elements it knows, so the
     columns are a table and the note is a quote --}}
<style>
table.blog-columns { width: 100%; margin-bottom: 1rem; border: 0; border-collapse: collapse; }
table.blog-columns td { display: block; border: 0; padding: 0; vertical-align: top; }
@media (min-width: 768px) { table.blog-columns td { display: table-cell; width: 50%; padding-right: 1.5rem; } table.blog-columns td:last-child { padding-right: 0; } }
blockquote.blog-note { margin: 0 0 1rem; border: 0; border-left: 4px solid rgb(var(--accent)); border-radius: .75rem; background: rgb(var(--soft)); padding: 1rem 1.25rem; font-style: normal; }
blockquote.blog-note > :last-child { margin-bottom: 0; }
.blog-button a { display: inline-block; border-radius: 9999px; background: rgb(var(--ink)); padding: .7rem 1.5rem; font-weight: 600; color: #fff; text-decoration: none; }
</style>
