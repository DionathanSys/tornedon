<style>
    .dfe-column-manager-modal .fi-ta-col-manager-items {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        columns: auto;
        margin-top: 0;
        gap: 1.5rem;
    }

    .dfe-column-manager-modal .fi-ta-col-manager-item {
        min-width: 0;
        padding-top: 0;
    }

    .dfe-column-manager-modal .fi-ta-col-manager-label {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    @media (min-width: 48rem) {
        .dfe-column-manager-modal .fi-ta-col-manager-items {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }
</style>
