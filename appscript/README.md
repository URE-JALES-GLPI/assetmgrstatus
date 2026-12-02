# Página das escolas (Google Apps Script)

Cada escola entra com o login dela, vê só as máquinas dela e muda o status, que vale no GLPI em cerca
de um minuto. Também transfere máquinas: para a **URE** (espera aprovação; aprovada, cria o card no
Tralla e envia o relatório por e-mail) ou para a **Assistência Técnica** (fica Em manutenção até a
escola confirmar o retorno). O GLPI é quem chama o Google: nada precisa ser aberto na rede.

Em **Escolas → Configuração → Transferência para a URE**, informe os e-mails do relatório e o quadro.

## Inventários, termo e painel

- **Inventários:** em **Sou da URE**, abra uma escola e veja a página como a escola vê. O que for feito vale no nome da pessoa da URE.
- **Busca em todas as escolas, resumo e histórico da máquina:** em **Inventários**, só para a URE.
- **Último acesso das escolas:** no **Painel** e em **Inventários**, só para a URE. É anotado a partir da publicação desta versão.
- **Avisos:** no **Painel**, para todas as escolas ou uma só, por 1, 7, 30 dias ou até remover.
- **Excel e impressão:** saem com o filtro que estiver na tela.
- **Sincronização parada:** depois de 15 minutos sem o GLPI buscar, a página avisa.
- **Inservível:** só a URE tira a máquina desse status, na página (com confirmação) ou no GLPI.
- **Retirada:** quando o card do Tralla entra na Retirada, a escola recebe um e-mail (uma vez por máquina).
- **Termo no Assignat-ure:** cadastre uma fonte genérica com identificador `transferencia`, usando a URL e o token de
  **Escolas → Configuração**. Cada transferência aprovada vira um pedido de assinatura.
- **Painel:** na página, em **Sou da URE**. Mais de 30 dias na assistência aparece em destaque, lá e em **Pedidos**.

## Publicar

1. Em <https://script.google.com>, crie um **Novo projeto**.
2. Cole `Code.gs` no arquivo `Code.gs`. Crie um arquivo HTML chamado **Index** e cole `Index.html`.
3. Em **Configurações do projeto**, marque o fuso de São Paulo.
4. Escolha a função `configurar`, clique em **Executar**, autorize e copie o **segredo** do registro.
5. **Implantar → Nova implantação → App da Web**, executar como **eu**, acesso **qualquer pessoa**.
   Copie a URL que termina em `/exec`.
6. No GLPI, em **Inventário → Escolas → Configuração**, cole a URL e o segredo, salve e clique em
   **Testar conexão**.
7. Em **Logins**, clique em **Criar os logins que faltam** e copie as senhas (só aparecem uma vez).
8. Clique em **Sincronizar agora**. A URL `/exec` já abre a página para as escolas.

Ao mudar o script: **Implantar → Gerenciar implantações → Editar → Nova versão** (mantém a URL).

## Página própria (recomendada)

A URL `/exec` pode dar erro em navegador com várias contas Google. A página `docs/status/index.html`
no GitHub Pages não tem esse problema e é a única em que o botão do Google funciona.

1. Cole a URL `/exec` em `SCRIPT_URL` de `docs/status/index.html` e suba.
2. No GitHub: **Settings → Pages → Deploy from a branch → main → /docs**.

`docs/status/index.html` é cópia de `appscript/Index.html`; só `SCRIPT_URL` muda.

## Entrar com Google (opcional)

1. Em <https://console.cloud.google.com>, crie um projeto e configure a **tela de consentimento**
   (público externo, publicada; não precisa de escopos extras).
2. **Credenciais → Criar credenciais → ID do cliente OAuth → Aplicativo da Web**. Em **Origens
   JavaScript autorizadas**, coloque o endereço do GitHub Pages, sem caminho
   (`https://ure-jales-glpi.github.io`).
3. Cole o ID do cliente em **Escolas → Configuração** e cadastre os e-mails de cada escola em
   **Logins** (ou use **Trazer e-mails do Tralla**).

## Segurança

- A escola troca a própria senha no botão **Senha**; a URE troca a de uma ou de todas em **Logins**. Se
  as duas mudarem ao mesmo tempo, vale a da URE.
- **Sou da URE**: cada pessoa cria o próprio acesso em **Logins**. A página só registra a decisão; o GLPI
  confere de novo se o usuário está ativo e tem ADMIN e Editar antes de aplicar, no nome dele.
- Senha só como PBKDF2 com sal; 5 tentativas e o CIE espera 15 minutos.
- Na transferência, o CPF/RG de quem entrega fica na fila do Drive só até o GLPI buscar. No GLPI fica
  cifrado; o e-mail e as listas mostram só os 3 primeiros números.
- Sessão cai com 30 minutos parada, com 8 horas, ou quando o login da escola muda no GLPI.
- O GLPI confere tudo de novo ao receber e ao aprovar: escola, tipo, status, transferência e se a
  máquina mudou no meio do caminho (conflito). Pedido repetido é ignorado pelo número único.
- No Drive ficam as máquinas, os e-mails e o hash das senhas. A pasta é só de quem publicou: não
  compartilhe.

## Testes

`php tests/remote.php` e `node tests/appscript.js` usam dados simulados, sem GLPI nem Google.
