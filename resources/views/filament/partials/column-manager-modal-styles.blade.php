<style>
    .fi-ta-col-manager-modal .fi-ta-col-manager-items.fi-grid.fi-grid-direction-col {
        columns: auto;
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        column-gap: calc(var(--spacing) * 6);
        margin-top: calc(var(--spacing) * -6);
    }

    .fi-ta-col-manager-modal .fi-ta-col-manager-item {
        min-width: 0;
    }

    .fi-ta-col-manager-modal .fi-ta-col-manager-label {
        min-width: 0;
    }

    .fi-ta-col-manager-modal .fi-ta-col-manager-label span {
        min-width: 0;
        overflow-wrap: anywhere;
    }

    @media (max-width: 640px) {
        .fi-ta-col-manager-modal .fi-ta-col-manager-items.fi-grid.fi-grid-direction-col {
            grid-template-columns: minmax(0, 1fr);
        }
    }
</style>
