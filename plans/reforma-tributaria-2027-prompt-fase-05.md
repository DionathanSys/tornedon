Continue a implementação da reforma tributária 2027 do Tornedon pela **fase 05 — motor de determinação e cálculo fiscal**.

Antes de alterar o código:
1. Leia `AGENTS.md` e `plans/reforma-tributaria-2027-status.md`.
2. Consulte `plans/reforma-tributaria-2027-fase-00.md` e `plans/reforma-tributaria-2027-fase-04.md` conforme necessário.
3. Confira o estado do Git e preserve alterações que não pertencem à reforma.

Implemente a fase 05 seguindo o escopo e os critérios de aceite registrados no arquivo de status. O responsável com auxílio do contador informa manualmente os parâmetros; não haverá integração automática de alíquotas ou apuração do Simples. Preserve o fluxo requisição/OS/OP → fatura → documentos fiscais, os valores comerciais e o isolamento por empresa.

Conecte os componentes existentes de regime, enquadramento, regra e alíquotas ao motor fiscal. Calcule bases e valores com precisão decimal, respeite vigências e preserve documentos autorizados e dados de origem. Verifique no código os pontos de atenção do status antes de reaproveitar bases ou snapshots. Não presuma suporte fiscal que ainda dependa de confirmação contratual.

Trabalhe nesta fase e valide com testes pertinentes. Ao concluir, atualize `plans/reforma-tributaria-2027-status.md` com entregas, resultado dos testes, limitações e próxima fase.

Mantenha as respostas objetivas: alterações, testes e pendências. Evite repetir o planejamento inteiro ou reler arquivos que não são relevantes. Não faça commit ou push sem solicitação explícita.
