{{-- The BibTeX entry of a publication, in the list and on its page. $id is the start of the ids on the page. --}}
<details class="x-details">
    <summary>BibTeX</summary>
    <pre class="x-cite x-pre" id="{{ $id }}-bib">{{ \App\Database\Citation::bibtex($publication) }}</pre>
    <button type="button" class="btn btn-outline x-btn-sm" data-copy="{{ $id }}-bib" data-copied="BibTeX entry copied. It is also shown above." data-blocked="The BibTeX entry is shown above. Select it and copy it." hidden>Copy BibTeX</button>
</details>
