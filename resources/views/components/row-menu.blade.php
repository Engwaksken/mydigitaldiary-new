{{--
    The ⋮ button holding every action of a row or card (styles:
    public/css/data-table.css .pm-dt-menu*, behaviour: public/js/data-table.js).
    Give each action in the slot class="pm-dt-menu-item", plus "is-danger" for
    deletes; a form may wrap its button.
--}}
@props(['label' => 'this item'])

<details {{ $attributes->class(['pm-dt-menu', 'shrink-0']) }}>
    <summary class="pm-dt-icon-btn" title="More actions" aria-label="Actions for {{ $label }}">
        <i class="fa-solid fa-ellipsis-vertical text-sm" aria-hidden="true"></i>
    </summary>
    <div class="pm-dt-menu-list">
        {{ $slot }}
    </div>
</details>
