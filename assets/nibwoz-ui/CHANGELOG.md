# Changelog — NIBWOZ UI

## 1.4.0 — 30/11/2026
- Componente novo `Ui::about( array $args )`: a seção Sobre padrão de todos os plugins NIBWOZ (modelo: NIBWOZ hCaptcha 1.3.8). Cabeçalho, grade com Development, Support and documentation, About NIBWOZ e Storage and connections, e segunda grade opcional (Uninstall, Restore default settings) desenhada por callbacks do plugin.
- Nomes (Brinsley Aragão, NIBWOZ), e-mail, links e ícones fixos no kit; todos os rótulos chegam traduzidos em `$args` (chaves e textos-padrão em inglês e pt_BR no README). Links externos com `target="_blank" rel="noopener noreferrer"`; ícones `aria-hidden`; saída escapada.
- A faixa `.nwz-about-hero` deixa de ser usada na seção Sobre (a classe continua no CSS por compatibilidade).
- Nenhuma mudança de CSS ou JS além do número da versão.
- Namespace `NIBWOZ\UI\V1_4_0`.

## 1.3.0 — 30/11/2026
- Campos blindados contra CSS de tema, plugins e ambiente (origem: NIBWOZ hCaptcha 1.3.5 a 1.3.7, onde o campo de senha ficava com cerca de 49 px e borda mais escura num site de produção). Escopo `.wp-core-ui .wrap.nwz-ui` e `!important` em todas as propriedades visuais de `input[type=text|password|email|search|tel|number|url]`, `select` e `textarea`: borda 1 px `--nwz-gray`, raio 6 px, fundo branco, texto `#1e1e1e`, Manrope 14 px (16 px abaixo de 783 px), peso 400, 40 px de altura, padding 0 12 px, margem 0 1 px.
- Campo de senha estilizado como os campos de texto (antes ficava com o estilo do core: raio 2 px e borda `#949494`).
- `select` com 40 px também abaixo de 783 px (antes 42 px), padding 0 24 px 0 12 px, `line-height` 38 px e a seta do core fixada.
- `textarea` monoespaçada 13 px mantida, com padding 8 px 12 px, altura mínima 96 px e margem 0.
- Foco dos campos só com a borda azul de 2 px (borda `--nwz-blue` + anel de 1 px), sem o contorno afastado. Botões, links e `summary` mantêm o contorno de 2 px.
- `.nwz-inline-field > div` com `align-items: center`: no celular o campo fica com 40 px em vez de esticar até os 44 px do botão.
- Ajudas (`.nwz-field > small`, `.nwz-toggle-text small`) com estilo fixo: `--nwz-text-3`, 10,8333 px, `line-height` 1,45.
- Padrão documentado: campo com botão e ajuda (`.nwz-field > .nwz-inline-field + small`).
- Namespace `NIBWOZ\UI\V1_3_0`.

## 1.2.0 — 23/11/2026
- Botão ocupado (`.is-busy`, `data-nwz-busy-on-submit`): o ícone do botão passa a ser o de atualização (`dashicons-update`) enquanto gira, em vez de girar o ícone original (o "salvo" girando não fazia sentido). Clique bloqueado enquanto ocupado; voltar pelo histórico (bfcache) solta o botão.
- Aviso temporário novo: `Ui::toast( $mensagem, 'success'|'info', $ms = 4000 )` e evento `nwz:toast` para AJAX. Pílula grande no centro da tela (18 px, 700), entra com fade e escala e some com fade de 0,4 s; pausa com o ponteiro em cima; Esc ou clique fecham; `role="status"` anunciado pelo leitor de tela. Substitui o aviso fixo de sucesso no topo. Erros continuam em `Ui::notice()`.
- Token novo `--nwz-shadow-toast`.
- Namespace `NIBWOZ\UI\V1_2_0`.

## 1.1.0 — 22/11/2026
- Cores da marca NIBWOZ no kit: azul `#004fac` (predominante), verde `#3a9544`, escura `#2c3e50`, cinza `#7f8c8d`, clara `#e7e9ee`, laranja `#ffbf24`. Tokens novos `--nwz-dark`, `--nwz-gray`, `--nwz-light`, `--nwz-orange` e variações `-text`, `-strong`, `-tint`, `-line`.
- Todas as cores escritas direto no CSS (fundos de aviso, selos, indicadores, zona de perigo, código) passam a usar tokens derivados das 6 cores.
- Texto principal na escura `#2c3e50`; textos secundários derivados da cinza. Verde, cinza e laranja ganham tons escurecidos para texto (contraste acima de 4,5:1).
- Laranja substitui o âmbar; `--nwz-amber` e `.is-amber` continuam como apelidos. O indicador violeta passa a usar a escura (`.is-dark`; `.is-violet` continua como apelido). `Ui::stat()` aceita `orange` e `dark` e converte `amber` e `violet`.
- Bordas de campo na cinza da marca (3,48:1) e foco azul; interruptor desligado na cinza.
- Fontes: Manrope variável no texto e Changa 800 no nome do produto e no título do Sobre, servidas pela pasta `fonts/` do kit (SIL OFL 1.1), sem Google Fonts remoto.
- Alterações não salvas: pílula laranja (`nwz-orange-tint` com borda `nwz-orange`, texto `nwz-orange-strong`, 7,04:1) com ponto e brilho pulsantes; o botão Salvar ganha anel laranja enquanto houver pendência (`:has()`); `role="status"` no marcador para leitores de tela; no celular (até 560px) pílula e botão empilham na barra fixa. `prefers-reduced-motion` desliga o pulso.
- Wordmark em `#004fac`.
- Correção: o kicker do cabeçalho (branco a 85%) ficava com 4,24:1 sobre o fim do gradiente; agora branco a 92% (4,68:1).
- Namespace `NIBWOZ\UI\V1_1_0`.

## 1.0.0 — 22/11/2026
- Primeira versão, extraída do NWZ Cache 1.0.3 (implementação de referência).
- CSS limitado a `.nwz-ui`, variáveis `--nwz-*`, classes `nwz-*`; ícones de botão na cor do texto mesmo com Elementor e o esquema de cores do WordPress 7.
- JS comum: confirmação, alterações não salvas, botão ocupado.
- `Ui.php` (namespace `NIBWOZ\UI\V1_0_0`): estrutura com barra lateral e salvar único, cabeçalho, aviso, interruptor, número, indicador, selo, lista de definições.
- Página de referência com todos os componentes; axe sem violações (WCAG 2.1 AA) em 1440 px.
