<style>
    /* A grade cria novas linhas em vez de colunas extras fora do modal. */
    .stock-movements-column-manager .fi-ta-col-manager-items {
        display: grid;
        grid-template-columns: repeat(var(--cols-default), minmax(0, 1fr));
    }

    @media (min-width: 40rem) {
        .stock-movements-column-manager .fi-ta-col-manager-items {
            grid-template-columns: repeat(var(--cols-sm), minmax(0, 1fr));
        }
    }

    @media (min-width: 64rem) {
        .stock-movements-column-manager .fi-ta-col-manager-items {
            grid-template-columns: repeat(var(--cols-lg), minmax(0, 1fr));
        }
    }

    .stock-movements-column-manager .fi-ta-col-manager-label {
        min-width: 0;
        overflow-wrap: anywhere;
    }
</style>
