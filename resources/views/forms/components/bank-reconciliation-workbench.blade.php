<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @assets
        <script src="{{ \Illuminate\Support\Facades\Vite::asset('resources/js/bank-reconciliation-workbench.js') }}" type="module"></script>
    @endassets
    @php
        $bankSummary = $getBankSummary();
        $statementLineIds = array_column($bankSummary['lines'], 'id');
        sort($statementLineIds);
    @endphp
    <div
        class="brw"
        wire:key="bank-reconciliation-{{ $getKey() }}-{{ implode('-', $statementLineIds) }}"
        wire:ignore
        x-data="bankReconciliationWorkbench({
            state: $wire.entangle(@js($getStatePath())),
            bank: @js($bankSummary),
            categoryOptions: @js($getCategoryOptions()),
            loadExpenseOptions: () => $wire.callSchemaComponentMethod(@js($getKey()), 'getRetainedExpenseOptions', {}),
            idempotencyKey: @js((string) \Illuminate\Support\Str::uuid()),
            searchRecords: (type, search, page) => $wire.callSchemaComponentMethod(@js($getKey()), 'searchRecords', { type, search, page }),
            loadSuggestions: () => $wire.callSchemaComponentMethod(@js($getKey()), 'loadSuggestions', {}),
            loadCompositions: () => $wire.callSchemaComponentMethod(@js($getKey()), 'loadCompositions', {}),
            rejectSuggestions: (evaluationToken) => $wire.callSchemaComponentMethod(@js($getKey()), 'rejectSuggestions', { evaluationToken }),
            submit: () => $wire.callMountedAction(),
        })"
    >
        <div class="brw-layout">
            <aside class="brw-bank">
                <div class="brw-eyebrow"><x-filament::icon icon="heroicon-o-building-library" /> Extrato bancário</div>
                <h3 x-text="bank.account"></h3>
                <div class="brw-bank-total" x-text="money(bank.total_cents)"></div>
                <p class="brw-muted" x-text="bank.lines.length + (bank.lines.length === 1 ? ' lançamento selecionado' : ' lançamentos selecionados')"></p>
                <span class="brw-badge" x-text="bank.inflow ? 'Entrada no banco' : 'Saída do banco'"></span>
                <button type="button" class="brw-bank-toggle" @click="bankExpanded = !bankExpanded" :aria-expanded="bankExpanded" x-text="bankExpanded ? 'Ocultar lançamentos' : 'Ver os lançamentos do extrato'"></button>
                <div class="brw-bank-lines" :class="{ 'is-expanded': bankExpanded }">
                    <template x-for="line in bank.lines" :key="line.id">
                        <div class="brw-bank-line">
                            <div class="brw-row"><span x-text="line.date"></span><strong x-text="money(line.amount_cents)"></strong></div>
                            <p x-text="line.description"></p>
                        </div>
                    </template>
                </div>
                <div class="brw-bank-tip"><x-filament::icon icon="heroicon-o-arrow-right-circle" /><p>Selecione ao lado os registros que, juntos, correspondem a este valor.</p></div>
            </aside>

            <section class="brw-system" aria-label="Registros do sistema">
                <div x-show="isRetained" x-cloak>
                    <p class="brw-muted" x-show="expenseOptionsLoading" role="status">Carregando cadastros das despesas retidas…</p>
                    <div x-show="expenseOptionsError" role="alert">
                        <p class="brw-date-warning" x-text="expenseOptionsError"></p>
                        <button type="button" class="brw-text-button" @click="loadExpenseOptions()" :disabled="expenseOptionsLoading">Tentar novamente</button>
                    </div>
                </div>
                <div class="brw-section-heading"><div><div class="brw-eyebrow">Registros do sistema</div><h3>O que corresponde a esse lançamento?</h3></div></div>
                <section class="brw-suggestions" aria-label="Sugestões recomendadas" :aria-busy="suggestionsLoading">
                    <div class="brw-suggestions-heading">
                        <div class="brw-eyebrow"><x-filament::icon icon="heroicon-o-sparkles" /> Sugestões recomendadas</div>
                        <button type="button" class="brw-text-button" :disabled="suggestionsLoading || !bank.valid" @click="loadSuggestions()">Atualizar sugestões</button>
                    </div>
                    <p class="brw-muted" x-show="bank.lines.length > 1">As sugestões correspondem aos lançamentos individuais. Confira a composição e o total da seleção.</p>
                    <p class="brw-muted" x-show="suggestionsLoading" role="status">Consultando sugestões atualizadas…</p>
                    <p class="brw-date-warning" x-show="suggestionsError" x-text="suggestionsError" x-cloak role="alert"></p>
                    <p class="brw-date-warning" x-show="suggestionsWarning" x-text="suggestionsWarning" x-cloak role="alert"></p>
                    <p class="brw-muted" x-show="!suggestionsLoading && !suggestionsError && !suggestionsWarning && !suggestions.length && !bundles.length" x-cloak>Nenhuma sugestão encontrada. Use a busca abaixo para localizar outros registros.</p>
                    <div class="brw-suggestion-list">
                        <template x-for="suggestion in visibleSuggestions" :key="suggestion.type + '-' + suggestion.id">
                            <div class="brw-suggestion-entry">
                                <button type="button" class="brw-record brw-suggestion" :class="{ 'is-selected': isSuggestionSelected(suggestion) }" role="checkbox" :aria-checked="isSuggestionSelected(suggestion)" :disabled="!canSelectSuggestion(suggestion)" @click="selectSuggestion(suggestion)">
                                    <span class="brw-check" aria-hidden="true" x-text="isSuggestionSelected(suggestion) ? '✓' : '+'"></span>
                                    <span class="brw-record-main">
                                        <small class="brw-suggestion-origin" x-text="suggestion.origin_label"></small>
                                        <strong x-text="suggestion.party || suggestion.description"></strong>
                                        <span x-text="(suggestion.party ? suggestion.description + ' · ' : '') + '#' + suggestion.id + ' · ' + (suggestion.type === 'cash_movement' ? 'Lançado em ' : 'Vence em ') + (suggestion.date || '—')"></span>
                                        <small class="brw-suggestion-reason" x-text="suggestion.summary_reason"></small>
                                        <small class="brw-date-warning" x-show="suggestion.ambiguous">Correspondência ambígua: confira as alternativas.</small>
                                        <small class="brw-date-warning" x-show="suggestion.requires_review && !suggestion.ambiguous">Confira as diferenças antes de conciliar.</small>
                                    </span>
                                    <span class="brw-record-value"><strong x-text="money(suggestion.amount_cents)"></strong><small class="brw-confidence" :class="'is-' + suggestion.confidence" title="Classificação por critérios de valor, data e identificação; não representa uma probabilidade de acerto." x-text="suggestion.confidence_label"></small><small class="brw-date-warning" x-show="suggestion.date_exception">Data fora da margem</small><span class="brw-category-warning" x-show="suggestion.needs_category" x-cloak><x-filament::icon icon="heroicon-o-exclamation-triangle" />Sem categoria</span></span>
                                </button>
                                <details class="brw-suggestion-details">
                                    <summary>Ver motivos e detalhes</summary>
                                    <p x-text="suggestion.reason"></p>
                                    <template x-for="(evidence, index) in suggestion.evidence" :key="index"><p x-text="evidence"></p></template>
                                    <p x-show="bank.lines.length > 1" x-text="suggestion.bank_reference + (suggestion.statement_line_ids.length > 1 ? ' · Compatível com ' + suggestion.statement_line_ids.length + ' lançamentos' : '')"></p>
                                </details>
                            </div>
                        </template>
                    </div>
                    <div class="brw-suggestion-actions">
                        <button type="button" class="brw-text-button" x-show="suggestions.length > 1" :aria-expanded="suggestionsExpanded" @click="suggestionsExpanded = !suggestionsExpanded" x-text="suggestionsExpanded ? 'Recolher alternativas' : 'Ver outras correspondências (' + (suggestions.length - 1) + ')'"></button>
                        <button type="button" class="brw-text-button" x-show="!isRetained" :disabled="suggestionsLoading || !bank.valid" :aria-expanded="compositionsExpanded" @click="loadCompositions()" x-text="compositionsLoaded ? (compositionsExpanded ? 'Ocultar composições' : 'Ver composições (' + bundles.length + ')') : 'Buscar composição de várias contas'"></button>
                    </div>
                    <div class="brw-advanced" x-show="compositionsExpanded && !isRetained" x-cloak>
                        <div class="brw-suggestions-heading">
                            <div class="brw-eyebrow">Composições, baixas parciais e ajustes</div>
                            <button type="button" class="brw-text-button" :disabled="suggestionsLoading" @click="loadSuggestions(true)">Atualizar composições</button>
                        </div>
                        <p class="brw-muted" x-show="compositionsLoaded && !bundles.length">Nenhuma composição com identificação compatível foi encontrada. Use a busca manual para selecionar outros registros.</p>
                        <p class="brw-muted" x-show="items.length">Limpe a seleção para usar uma destas propostas.</p>
                        <template x-for="bundle in bundles" :key="bundle.key">
                            <details class="brw-bundle">
                                <summary>
                                    <span><strong x-text="bundle.label"></strong><small x-text="bundle.items[0]?.party || bundle.origin_label"></small></span>
                                    <span><strong x-text="money(bundle.total_cents)"></strong><small x-text="bundle.confidence_label"></small></span>
                                </summary>
                                <p class="brw-muted" x-text="bundle.origin_label"></p>
                                <p class="brw-muted" x-text="bundle.reason"></p>
                                <ul><template x-for="item in bundle.items" :key="item.id"><li><span x-text="(item.party || item.description) + ' · #' + item.id"></span><strong x-text="money(Math.round(item.suggested_amount * 100))"></strong></li></template></ul>
                                <p class="brw-date-warning" x-show="bundle.ambiguous">Existem outras composições possíveis. Confira os registros.</p>
                                <button type="button" class="brw-text-button" :disabled="suggestionsLoading || items.length > 0" @click="selectBundle(bundle)" x-text="bundle.kind === 'adjustment' ? 'Selecionar e revisar ajustes' : 'Usar esta proposta'"></button>
                            </details>
                        </template>
                    </div>
                    <p class="brw-muted" x-show="items.length && suggestions.some(suggestion => suggestion.type !== state.type)" x-cloak>Para selecionar uma sugestão de outra origem, limpe a seleção atual.</p>
                    <button type="button" class="brw-text-button" x-show="state.evaluation_token && (suggestions.length || bundles.length) && !suggestionsRejected" :disabled="rejectingSuggestions || suggestionsLoading" @click="rejectSuggestions()">Nenhuma destas sugestões corresponde</button>
                    <p class="brw-muted" x-show="suggestionsRejected" x-cloak role="status">Avaliação registrada. Continue pela busca manual para localizar a correspondência.</p>
                    <p class="brw-date-warning" x-show="feedbackError" x-text="feedbackError" x-cloak role="alert"></p>
                </section>
                <div class="brw-modes" role="group" aria-label="Tipo de conciliação">
                    <button type="button" class="brw-mode" :class="{ 'is-active': isMovement }" :aria-pressed="isMovement" @click="changeType('cash_movement')">
                        <x-filament::icon icon="heroicon-o-link" />
                        <span><strong>Já lançado no sistema</strong><small>Apenas vincular, sem nova baixa</small></span>
                    </button>
                    <button type="button" class="brw-mode" :class="{ 'is-active': !isMovement && !isRetained }" :aria-pressed="!isMovement && !isRetained" @click="changeType(bank.inflow ? 'receivable' : 'payable')">
                        <x-filament::icon icon="heroicon-o-document-currency-dollar" />
                        <span><strong x-text="bank.inflow ? 'Conta a receber em aberto' : 'Conta a pagar em aberto'"></strong><small x-text="bank.inflow ? 'Registrar o recebimento agora' : 'Registrar o pagamento agora'"></small></span>
                    </button>
                    <button type="button" x-show="bank.inflow" class="brw-mode" :class="{ 'is-active': isRetained }" :aria-pressed="isRetained" @click="changeType('retained_receipt')">
                        <x-filament::icon icon="heroicon-o-calculator" />
                        <span><strong>Recebimento com despesas retidas</strong><small>Baixar o bruto e gerar despesas pelo líquido</small></span>
                    </button>
                </div>

                <label class="brw-search">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" />
                    <span class="brw-sr-only">Buscar por descrição, cliente, fornecedor, número ou valor</span>
                    <input type="search" x-model="search" @input.debounce.350ms="load()" @keydown.enter.prevent="load()" placeholder="Busque por descrição, cliente, fornecedor, nº ou valor…" autocomplete="off" />
                </label>
                <div class="brw-results-heading"><span>Selecione um ou mais registros</span><span class="brw-muted">Valores mais próximos primeiro</span></div>
                <div class="brw-results" :aria-busy="loading">
                    <p class="brw-empty" x-show="loading && !results.length" role="status">Buscando registros…</p>
                    <div class="brw-empty" x-show="error" x-cloak role="alert"><p x-text="error"></p><button type="button" class="brw-text-button" @click="load()">Tentar novamente</button></div>
                    <div class="brw-empty" x-show="!loading && !error && !results.length" x-cloak>
                        <x-filament::icon icon="heroicon-o-magnifying-glass" />
                        <strong>Nenhum registro encontrado</strong>
                        <p>Tente outro nome, trecho da descrição ou valor. Confira também se a opção acima corresponde ao que você procura.</p>
                    </div>
                    <template x-for="record in results" :key="state.type + '-' + record.id">
                        <button type="button" class="brw-record" :class="{ 'is-selected': isSelected(record.id) }" role="checkbox" :aria-checked="isSelected(record.id)" @click="toggle(record)">
                            <span class="brw-check" aria-hidden="true" x-text="isSelected(record.id) ? '✓' : '+'"></span>
                            <span class="brw-record-main"><strong x-text="record.party || record.description"></strong><span x-text="record.party ? record.description : 'Registro #' + record.id"></span><small><span x-text="(isMovement ? 'Lançado em ' : 'Vence em ') + (record.date || '—')"></span> · #<span x-text="record.id"></span></small></span>
                            <span class="brw-record-value"><strong x-text="money(record.amount_cents)"></strong><small class="brw-match" x-show="record.exact_match">Mesmo valor do extrato</small><small class="brw-date-warning" x-show="record.date_exception">Data fora da margem</small><span class="brw-category-warning" x-show="record.needs_category" x-cloak><x-filament::icon icon="heroicon-o-exclamation-triangle" />Sem categoria</span></span>
                        </button>
                    </template>
                    <button type="button" class="brw-load-more" x-show="hasMore && !error" :disabled="loading" @click="load(true)" x-text="loading ? 'Carregando…' : 'Carregar mais registros'"></button>
                </div>

                <div class="brw-selection" x-show="items.length" x-cloak>
                    <div class="brw-selection-heading"><strong>Selecionados <span class="brw-count" x-text="items.length"></span></strong><button type="button" class="brw-text-button" @click="state = { ...state, items: [] }">Limpar seleção</button></div>
                    <div class="brw-selected-list">
                        <template x-for="item in items" :key="state.type + '-selected-' + entryKey(item)">
                            <div class="brw-selected-entry">
                              <div class="brw-selected-item">
                                <div class="brw-selected-title"><strong x-text="item.party || item.description"></strong><small x-text="item.description + ' · #' + item.id"></small><small class="brw-date-warning" x-show="item.date_exception">Data diferente da registrada no banco</small></div>
                                <div class="brw-edit-value">
                                    <strong x-show="isMovement" x-text="money(item.amount_cents)"></strong>
                                    <template x-if="!isMovement">
                                        <div>
                                            <span class="brw-amount-label" x-text="isRetained ? 'Recebimento bruto' : (bank.inflow ? 'Valor recebido' : 'Valor pago')"></span>
                                            <label class="brw-amount"><span>R$</span><input type="text" inputmode="decimal" :aria-label="'Valor da baixa do registro ' + item.id" :value="isRetained ? decimalCents(item.gross_cents) : decimal(item.amount)" @change="updateAmount(entryKey(item), $event.target.value)" @keydown.enter.prevent="$event.target.blur()" /></label>
                                            <small class="brw-muted" x-text="'Saldo: ' + money(item.amount_cents)"></small>
                                            <button type="button" class="brw-text-button" x-show="difference !== 0" @click="fillRemaining(entryKey(item))">Usar valor restante</button>
                                            <small class="brw-partial" x-show="itemCents(item) > 0 && remainingBalance(item) > 0" x-text="'Ficará em aberto: ' + money(remainingBalance(item))"></small>
                                            <small class="brw-match" x-show="itemCents(item) > 0 && remainingBalance(item) === 0">Parcela quitada</small>
                                            <small class="brw-date-warning" x-show="remainingBalance(item) < 0">Valor acima do saldo ajustado</small>
                                        </div>
                                    </template>
                                </div>
                                <button type="button" class="brw-remove" :aria-label="'Remover registro ' + item.id" @click="remove(entryKey(item))"><x-filament::icon icon="heroicon-o-x-mark" /></button>
                              </div>
                              <template x-if="!isMovement && item.needs_category">
                                  <div class="brw-classification" :class="{ 'is-pending': !Object.hasOwn(categories, item.financial_category_id) }">
                                      <div class="brw-classification-heading"><strong>Classificação financeira</strong><span class="brw-category-warning" x-show="!Object.hasOwn(categories, item.financial_category_id)"><x-filament::icon icon="heroicon-o-exclamation-triangle" />Categoria pendente</span><span class="brw-match" x-show="Object.hasOwn(categories, item.financial_category_id)">Categoria informada</span></div>
                                      <label class="brw-category-field"><span>Categoria financeira *</span><select required :aria-invalid="!Object.hasOwn(categories, item.financial_category_id)" :aria-label="'Categoria financeira da parcela ' + item.id" :value="item.financial_category_id || ''" @change="updateReceipt(entryKey(item), { financial_category_id: $event.target.value })"><option value="">Selecione a categoria</option><template x-for="(label, id) in categories" :key="id"><option :value="id" x-text="label" :selected="String(item.financial_category_id) === String(id)"></option></template></select></label>
                                      <p class="brw-adjustment-hint" x-text="Object.hasOwn(categories, item.financial_category_id) ? 'A categoria escolhida será salva na parcela ao conciliar.' : 'Esta parcela está sem classificação. Informe a categoria para concluir a conciliação.'"></p>
                                      <p class="brw-date-warning brw-category-empty" x-show="Object.keys(categories).length === 0">Nenhuma categoria disponível para este tipo de lançamento. Cadastre uma categoria ativa para a empresa.</p>
                                  </div>
                              </template>
                              <details class="brw-adjustments" x-show="!isMovement" :open="item.open_adjustments" @toggle="item.open_adjustments = $event.target.open">
                                  <summary><span>Juros, multa, desconto e observações</span><small x-show="hasAdjustments(item)" x-text="'Saldo ajustado: ' + money(adjustedBalance(item))"></small></summary>
                                  <div class="brw-adjustment-fields">
                                      <template x-for="adjustment in [{ key: 'interest_amount', label: 'Juros (+)' }, { key: 'fine_amount', label: 'Multa (+)' }, { key: 'discount_amount', label: 'Desconto (−)' }]" :key="adjustment.key">
                                          <label><span x-text="adjustment.label"></span><div class="brw-amount"><span>R$</span><input type="text" inputmode="decimal" :aria-label="adjustment.label + ' do registro ' + item.id" :value="isRetained ? decimalCents(item[adjustment.key + '_cents']) : (item[adjustment.key] === null ? '' : decimal(item[adjustment.key] || 0))" @change="updateCharge(entryKey(item), adjustment.key, $event.target.value)" @keydown.enter.prevent="$event.target.blur()" /></div></label>
                                      </template>
                                  </div>
                                  <div class="brw-adjustment-summary">
                                      <span x-text="'Saldo atual: ' + money(item.amount_cents)"></span>
                                      <strong x-text="'Saldo com ajustes: ' + money(adjustedBalance(item))"></strong>
                                  </div>
                                   <p class="brw-adjustment-hint">Juros e multa aumentam o saldo; desconto reduz o saldo. Os ajustes são aplicados uma única vez à parcela, mesmo com vários lançamentos bancários.</p>
                                   <p class="brw-date-warning" x-show="typeof item.adjustment_expected_cents === 'number'" x-text="'Diferença a explicar nos ajustes: ' + money(item.adjustment_expected_cents || 0)"></p>
                                  <label class="brw-notes"><span>Observações da baixa</span><textarea x-model="item.notes" rows="2" :aria-label="'Observações da baixa do registro ' + item.id" placeholder="Opcional"></textarea></label>
                               </details>
                               <template x-if="isRetained">
                                   <section class="brw-retained-expenses" aria-label="Despesas retidas">
                                       <div class="brw-selection-heading"><strong>Despesas retidas</strong><button type="button" class="brw-text-button" @click="addExpense(item)">Adicionar despesa</button></div>
                                       <p class="brw-muted">Informe a natureza da retenção. Cada despesa gera uma conta a pagar liquidada, sem usar o campo desconto.</p>
                                       <label x-show="bank.lines.length > 1"><span>Depósito deste recebimento</span>
                                           <select :value="item.statement_line_id" @change="assignLine(entryKey(item), $event.target.value)"><template x-for="line in bank.lines" :key="line.id"><option :value="line.id" x-text="line.date + ' · ' + money(line.amount_cents) + ' · #' + line.id"></option></template></select>
                                       </label>
                                       <button type="button" class="brw-text-button" x-show="bank.lines.length > 1" @click="splitReceipt(item)">Dividir recebimento em outro depósito</button>
                                       <template x-for="(expense, index) in (item.expenses ?? [])" :key="index">
                                           <div class="brw-retained-entry">
                                               <div class="brw-adjustment-fields">
                                                   <label><span>Valor da despesa</span><input type="text" inputmode="decimal" :value="decimalCents(expense.amount_cents)" @change="updateExpense(item, index, 'amount_cents', $event.target.value)" /></label>
                                                   <label><span>Categoria financeira *</span><select :value="expense.financial_category_id" @change="updateExpense(item, index, 'financial_category_id', $event.target.value)"><option value="">Selecione a categoria</option><template x-for="(label, id) in expenseOptions.categories" :key="id"><option :value="id" x-text="label"></option></template></select></label>
                                                   <label><span>Favorecido cadastrado</span><select :value="expense.supplier_id" @change="updateExpense(item, index, 'supplier_id', $event.target.value)"><option value="">Informar nome avulso</option><template x-for="(label, id) in expenseOptions.partners" :key="id"><option :value="id" x-text="label"></option></template></select></label>
                                                   <label x-show="!expense.supplier_id"><span>Nome do favorecido *</span><input type="text" :value="expense.manual_counterparty_name" @input="updateExpense(item, index, 'manual_counterparty_name', $event.target.value)" maxlength="255" /></label>
                                                   <label><span>Competência (padrão: data do depósito)</span><input type="date" :value="expense.competence_date" @change="updateExpense(item, index, 'competence_date', $event.target.value)" /></label>
                                                   <label><span>Centro de custo</span><select :value="expense.cost_center_id" @change="updateExpense(item, index, 'cost_center_id', $event.target.value)"><option value="">Herdar do recebível</option><template x-for="(label, id) in expenseOptions.cost_centers" :key="id"><option :value="id" x-text="label"></option></template></select></label>
                                                   <label><span>Centro de resultado</span><select :value="expense.result_center_id" @change="updateExpense(item, index, 'result_center_id', $event.target.value)"><option value="">Herdar do recebível</option><template x-for="(label, id) in expenseOptions.result_centers" :key="id"><option :value="id" x-text="label"></option></template></select></label>
                                                   <label><span>Descrição / observação</span><input type="text" :value="expense.description" @input="updateExpense(item, index, 'description', $event.target.value)" maxlength="255" /></label>
                                               </div>
                                               <button type="button" class="brw-text-button" @click="removeExpense(item, index)">Remover despesa</button>
                                           </div>
                                       </template>
                                       <p class="brw-effect" x-text="'Bruto: ' + money(itemCents(item)) + ' − despesas: ' + money(expenseTotal(item)) + ' = líquido: ' + money(itemCents(item) - expenseTotal(item))"></p>
                                   </section>
                               </template>
                            </div>
                        </template>
                    </div>
                    <p class="brw-effect" x-text="isRetained ? 'Serão criados recebimentos brutos e contas a pagar liquidadas pelas despesas. O extrato será vinculado pelo líquido, sem criar outra movimentação.' : (isMovement ? 'Os movimentos existentes serão apenas vinculados. Nenhum pagamento ou recebimento será duplicado.' : 'As baixas serão registradas nas datas do extrato. Valores parciais mantêm o saldo restante em aberto.')"></p>
                </div>
                <div class="brw-reason" x-show="needsReason" x-cloak>
                    <label for="{{ $getId() }}-reason">Por que a data do sistema é diferente da data do banco?</label>
                    <p>Um dos movimentos selecionados está fora da margem de dias configurada para esta conta.</p>
                    <textarea id="{{ $getId() }}-reason" x-model="state.exception_reason" rows="2" placeholder="Ex.: recebimento lançado pelo banco alguns dias depois."></textarea>
                </div>
            </section>
        </div>

        <footer class="brw-footer">
            <div class="brw-totals" aria-live="polite">
                <div><span>No banco</span><strong x-text="money(bank.total_cents)"></strong></div>
                <div x-show="isRetained"><span>Bruto</span><strong x-text="money(grossTotal)"></strong></div>
                <div x-show="isRetained"><span>Despesas retidas</span><strong x-text="money(retainedTotal)"></strong></div>
                <div><span>No sistema</span><strong x-text="money(selectedTotal)"></strong></div>
                <div class="brw-difference" :class="{ 'is-balanced': items.length && difference === 0 }"><span>Diferença</span><strong x-text="money(difference)"></strong></div>
            </div>
            <div class="brw-footer-bottom"><p class="brw-status" :class="{ 'is-balanced': canSubmit }" x-text="status" role="status"></p><div class="brw-footer-actions"><button type="button" class="brw-cancel" :disabled="submitting" @click="$wire.unmountAction()">Cancelar</button><button type="button" class="brw-submit" :disabled="!canSubmit || submitting" @click="submit()"><x-filament::icon icon="heroicon-o-check" /><span x-text="submitting ? 'Conciliando…' : 'Confirmar conciliação'"></span></button></div></div>
        </footer>
    </div>
    @once
        @include('forms.components.bank-reconciliation-workbench-styles')
    @endonce
</x-dynamic-component>
