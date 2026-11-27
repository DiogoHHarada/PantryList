/* =========================================================================
   PantryList — interações das páginas montadas no Elementor (JavaScript orientado a objetos).

   Os widgets são nativos do Elementor; este código só dá comportamento a eles.
   Cada classe abaixo estende Component e cuida dos elementos que têm a "Classe CSS"
   (Avançado > Classes CSS) indicada no seletor estático dela:

     pl-nav ............... Lista de ícones do menu: destaca o link da página atual
     pl-filtros ........... Botões de filtro da categoria: destaca o filtro (?status=) atual
     pl-confirmar ......... Botão que pede confirmação antes de seguir o link (excluir item)
     pl-excluir-categoria . Botão "Excluir categoria": pergunta para onde vão os itens
     pl-notificacoes ...... Botão que liga/desliga os avisos por e-mail
     pl-forca-senha ....... 4 barras (spans) no campo HTML do cadastro: força do campo "senha"
     pl-form-item ......... Formulário de item: mostra a foto do acervo (pl-foto-previa / pl-foto-texto)
     pl-lista ............. Tela da lista de compras (Loop Grid com pl-compra-* e botões pl-lista-*)
     pl-chat .............. Tela do assistente (pl-chat-mensagens, pl-chat-form, pl-chat-sugestao, pl-chat-nova)

   Nova interação: crie a classe, defina static selector e chame PantryList.register(Classe).
   ========================================================================= */
(function () {
  'use strict';

  const config = window.PantryListConfig || { rest: {}, nonce: '' };

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /* ---------- Base ---------- */

  class Component {
    static selector = '';

    constructor(el) {
      this.el = el;
    }

    $(selector) {
      return this.el.querySelector(selector);
    }

    $$(selector) {
      return Array.from(this.el.querySelectorAll(selector));
    }
  }

  /** POST/GET com JSON no REST do WordPress; erros viram Error com mensagem pronta para mostrar. */
  class RestClient {
    constructor(url) {
      this.url = url;
    }

    async request(method, payload, fallback = 'Não foi possível salvar. Tente de novo.') {
      let response;
      try {
        response = await fetch(this.url, {
          method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
          body: payload ? JSON.stringify(payload) : undefined
        });
      } catch (err) {
        throw new Error('Sem conexão com o servidor. Verifique sua internet e tente de novo.');
      }
      const data = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(data.code === 'rest_cookie_invalid_nonce'
          ? 'Sua sessão expirou. Recarregue a página e tente de novo.'
          : (data.message || fallback));
      }
      return data;
    }

    post(payload, fallback) {
      return this.request('POST', payload, fallback);
    }

    get() {
      return this.request('GET');
    }
  }

  /* ---------- Caixa de diálogo ----------
     Dialog.confirm({ title, text, ok, danger, choices: [{ value, label, ok }] }) => Promise<true | valor | false>
     Dialog.alert({ title, text, copy }) */

  class Dialog {
    constructor(options, withCancel) {
      this.options = options;
      this.withCancel = withCancel;
    }

    static confirm(options) {
      return new Dialog(options, true).open();
    }

    static alert(options) {
      return new Dialog(options, false).open();
    }

    template() {
      const o = this.options;
      return '<form method="dialog">' +
        '<h2 class="pl-dialog__title">' + esc(o.title) + '</h2>' +
        (o.text ? '<p class="pl-dialog__text">' + esc(o.text) + '</p>' : '') +
        (o.copy ? '<textarea class="pl-dialog__copy" readonly rows="6">' + esc(o.copy) + '</textarea>' : '') +
        (o.choices ? '<select class="pl-dialog__select" aria-label="' + esc(o.text || o.title) + '">' +
          o.choices.map((c) => '<option value="' + esc(c.value) + '">' + esc(c.label) + '</option>').join('') + '</select>' : '') +
        '<div class="pl-dialog__actions">' +
          (this.withCancel ? '<button type="submit" value="cancel" class="pl-dialog__btn">' + esc(o.cancel || 'Cancelar') + '</button>' : '') +
          '<button type="submit" value="ok" class="pl-dialog__btn ' + (o.danger ? 'pl-dialog__btn--perigo' : 'pl-dialog__btn--principal') + '">' + esc(o.ok || 'OK') + '</button>' +
        '</div></form>';
    }

    open() {
      return new Promise((resolve) => {
        const dlg = document.createElement('dialog');
        dlg.className = 'pl-dialog';
        dlg.innerHTML = this.template();
        document.body.appendChild(dlg);
        const select = dlg.querySelector('select');
        const okBtn = dlg.querySelector('[value="ok"]');
        if (select) {
          select.addEventListener('change', () => {
            const choice = this.options.choices[select.selectedIndex];
            okBtn.textContent = (choice && choice.ok) || this.options.ok || 'OK';
          });
        }
        dlg.addEventListener('close', () => {
          const ok = dlg.returnValue === 'ok';
          resolve(select ? (ok && select.value) : ok);
          dlg.remove();
        });
        dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close('cancel'); });
        dlg.showModal();
        const copy = dlg.querySelector('.pl-dialog__copy');
        if (copy) { copy.focus(); copy.select(); }
        // Em ações destrutivas o foco começa em "Cancelar", para Enter não excluir sem querer.
        else dlg.querySelector(this.withCancel ? '[value="cancel"]' : '[value="ok"]').focus();
      });
    }
  }

  /* ---------- Menu: link da página atual ---------- */

  class ActiveNav extends Component {
    static selector = '.pl-nav';

    constructor(el) {
      super(el);
      const here = ActiveNav.clean(location.href);
      const home = ActiveNav.clean(location.origin + ActiveNav.home());
      const cat = new URLSearchParams(location.search).get('cat');
      // Na navegação inferior (sem categorias), categoria, item e formulários ficam "dentro" do Início.
      const insideHome = el.classList.contains('pl-nav-inferior') && /\/app\/(categoria|item|novo-item|nova-categoria)\//.test(location.pathname);
      this.$$('a[href]').forEach((a) => {
        const url = new URL(a.href, location.href);
        const target = ActiveNav.clean(url.href);
        const linkCat = url.searchParams.get('cat');
        const active = linkCat
          ? linkCat === cat
          : target === here || (target !== home && here.indexOf(target + '/') === 0) || (target === home && insideHome);
        if (active) {
          a.classList.add('is-active');
          a.setAttribute('aria-current', 'page');
        }
      });
    }

    static home() {
      const link = document.querySelector('link[rel="https://api.w.org/"]');
      return link ? new URL(link.href).pathname.replace(/wp-json\/?$/, '') : '/';
    }

    /** URL sem parâmetros e sem barra final, para comparar páginas. */
    static clean(url) {
      const u = new URL(url, location.href);
      return (u.origin + u.pathname).replace(/\/$/, '');
    }
  }

  /** Filtros da tela de categoria: o botão do ?status= atual fica destacado. */
  class FilterChips extends Component {
    static selector = '.pl-filtros';

    constructor(el) {
      super(el);
      const status = new URLSearchParams(location.search).get('status') || '';
      this.$$('a[href]').forEach((a) => {
        const on = (new URL(a.href, location.href).searchParams.get('status') || '') === status;
        a.classList.toggle('is-active', on);
        a.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }
  }

  /* ---------- Botão com confirmação (excluir item) ---------- */

  class ConfirmLink extends Component {
    static selector = '.pl-confirmar';

    constructor(el) {
      super(el);
      el.addEventListener('click', (e) => {
        const link = e.target.closest('a[href]');
        if (!link) return;
        e.preventDefault();
        this.confirm(link.href);
      });
    }

    async confirm(href) {
      const ok = await Dialog.confirm({
        title: this.el.getAttribute('data-titulo') || 'Excluir?',
        text: this.el.getAttribute('data-texto') || 'Essa ação não pode ser desfeita.',
        ok: this.el.getAttribute('data-ok') || 'Excluir',
        danger: true
      });
      if (ok) location.href = href;
    }
  }

  /** Excluir categoria: com itens, pergunta para qual categoria eles vão (ou se vão junto). */
  class DeleteCategory extends ConfirmLink {
    static selector = '.pl-excluir-categoria';

    async confirm(href) {
      const nome = (document.querySelector('.pl-titulo-tela') || {}).textContent || 'esta categoria';
      let cats = [];
      try { cats = await new RestClient(config.rest.categorias).get(); } catch (err) { /* segue sem escolhas */ }
      const id = new URL(href).searchParams.get('item_id');
      const atual = cats.find((c) => String(c.id) === id);
      const n = atual ? atual.itens : 0;
      const options = { title: 'Excluir a categoria “' + nome.trim() + '”?', ok: 'Excluir categoria', danger: true };
      if (n) {
        options.text = 'Ela tem ' + n + (n === 1 ? ' item. Escolha para qual categoria ele vai ou exclua-o junto:' : ' itens. Escolha para qual categoria eles vão ou exclua-os junto:');
        options.choices = cats.filter((c) => String(c.id) !== id).map((c) => ({ value: c.id, label: c.nome }))
          .concat([{ value: 'excluir', label: n === 1 ? 'Excluir o item junto com a categoria' : 'Excluir os ' + n + ' itens junto com a categoria', ok: n === 1 ? 'Excluir categoria e item' : 'Excluir categoria e itens' }]);
      } else {
        options.text = 'A categoria está vazia e será removida. Essa ação não pode ser desfeita.';
      }
      const result = await Dialog.confirm(options);
      if (!result) return;
      const url = new URL(href);
      if (n) url.searchParams.set('destino', result);
      location.href = url.toString();
    }
  }

  /* ---------- Notificações por e-mail ---------- */

  class NotificationToggle extends Component {
    static selector = '.pl-notificacoes';

    constructor(el) {
      super(el);
      this.api = new RestClient(config.rest.notificacoes);
      this.label = this.$('.elementor-button-text') || el;
      el.addEventListener('click', (e) => { e.preventDefault(); this.toggle(); });
    }

    get on() {
      return /ligad/i.test(this.label.textContent) && !/deslig/i.test(this.label.textContent);
    }

    async toggle() {
      const next = !this.on;
      const before = this.label.textContent;
      this.label.textContent = before.replace(next ? /Desligadas/ : /Ligadas/, next ? 'Ligadas' : 'Desligadas');
      try {
        await this.api.post({ ativo: next });
      } catch (err) {
        this.label.textContent = before;
        Dialog.alert({ title: 'Não foi possível salvar', text: err.message });
      }
    }
  }

  /* ---------- Força da senha (cadastro) ---------- */

  class PasswordStrength extends Component {
    static selector = '.pl-forca-senha';

    constructor(el) {
      super(el);
      this.bars = Array.from(el.children);
      this.input = document.querySelector('[name="form_fields[senha]"]');
      if (this.input) this.input.addEventListener('input', () => this.update());
    }

    static score(value) {
      let score = 0;
      if (value.length >= 8) score++;
      if (/[a-z]/i.test(value) && /\d/.test(value)) score++;
      if (/[A-Z]/.test(value) && /[a-z]/.test(value)) score++;
      if (/[^a-z0-9]/i.test(value) || value.length >= 12) score++;
      return value.length < 8 ? Math.min(score, 1) : score;
    }

    update() {
      const score = PasswordStrength.score(this.input.value);
      this.bars.forEach((bar, i) => bar.classList.toggle('is-on', i < score));
    }
  }

  /* ---------- Formulário de item: foto automática do acervo ---------- */

  class PhotoMatcher {
    constructor(index) {
      this.index = index || {}; // { termo normalizado: url }
    }

    static normalize(text) {
      return (text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
    }

    /** Termo do acervo que aparece no nome como palavra inteira; vale o mais longo. */
    match(nome) {
      const haystack = ' ' + PhotoMatcher.normalize(nome) + ' ';
      let best = '';
      let bestLen = 0;
      Object.entries(this.index).forEach(([term, url]) => {
        if (term.length > bestLen && haystack.indexOf(' ' + term + ' ') !== -1) {
          best = url;
          bestLen = term.length;
        }
      });
      return best;
    }
  }

  class ItemForm extends Component {
    static selector = '.pl-form-item';

    constructor(el) {
      super(el);
      this.matcher = new PhotoMatcher(config.acervo);
      this.nome = this.$('[name="form_fields[nome]"]');
      this.img = document.querySelector('.pl-foto-previa img');
      this.text = document.querySelector('.pl-foto-texto .elementor-heading-title, .pl-foto-texto p, .pl-foto-texto');
      if (!this.nome || !this.img) return;
      // Imagem "sem foto": atributo data-vazio do widget Imagem (Avançado > Atributos).
      const box = this.img.closest('.pl-foto-previa');
      this.empty = (box && box.getAttribute('data-vazio')) || this.img.getAttribute('src');
      this.defaultText = this.text ? this.text.textContent : '';
      this.nome.addEventListener('input', () => this.update());
      this.update();
    }

    update() {
      const url = this.matcher.match(this.nome.value);
      this.img.src = url || this.empty;
      this.img.removeAttribute('srcset');
      if (this.text) {
        this.text.textContent = url ? 'Foto escolhida pelo nome do produto'
          : (this.nome.value.trim() ? 'Ainda não temos foto para este item' : this.defaultText);
      }
    }
  }

  /* ---------- Lista de compras ---------- */

  class ShoppingList extends Component {
    static selector = '.pl-lista';

    constructor(el) {
      super(el);
      this.api = new RestClient(config.rest.lista);
      this.busy = false;
      this.$$('.pl-estado').forEach((mark) => {
        const item = mark.closest('.e-loop-item');
        if (item) {
          item.dataset.id = mark.dataset.id;
          item.classList.toggle('is-done', mark.dataset.feito === '1');
        }
      });
      el.addEventListener('click', (e) => this.onClick(e));
      this.updateStockButton();
    }

    /** "Enviar itens comprados ao estoque" só aparece com algum item marcado. */
    updateStockButton() {
      const btn = this.$('.pl-lista-estoque');
      if (btn) btn.hidden = !this.$('.e-loop-item.is-done');
    }

    onClick(e) {
      const target = e.target.closest('.pl-compra-marcar, .pl-compra-menos, .pl-compra-mais, .pl-compra-remover, .pl-sugestao-adicionar, .pl-lista-estoque, .pl-lista-esvaziar, .pl-lista-compartilhar');
      if (!target) return;
      e.preventDefault();
      const item = target.closest('.e-loop-item');
      const cls = target.classList;
      if (cls.contains('pl-compra-marcar')) this.toggle(item);
      else if (cls.contains('pl-compra-menos')) this.quantity(item, -1);
      else if (cls.contains('pl-compra-mais')) this.quantity(item, 1);
      else if (cls.contains('pl-compra-remover')) this.remove(item);
      else if (cls.contains('pl-sugestao-adicionar')) this.addSuggestion(item);
      else if (cls.contains('pl-lista-estoque')) this.toStock();
      else if (cls.contains('pl-lista-esvaziar')) this.clear();
      else if (cls.contains('pl-lista-compartilhar')) this.share();
    }

    async call(payload) {
      if (this.busy) return null;
      this.busy = true;
      this.el.setAttribute('aria-busy', 'true');
      try {
        const data = await this.api.post(payload);
        this.updateCounts(data);
        return data;
      } catch (err) {
        Dialog.alert({ title: 'Lista de compras', text: err.message });
        return null;
      } finally {
        this.busy = false;
        this.el.removeAttribute('aria-busy');
      }
    }

    updateCounts(data) {
      document.querySelectorAll('[data-pl-lista="total"]').forEach((n) => { n.textContent = data.total; });
      document.querySelectorAll('[data-pl-lista="feitos"]').forEach((n) => { n.textContent = data.feitos; });
      const empty = this.$('.pl-lista-vazia');
      if (empty) empty.hidden = data.total > 0;
    }

    async toggle(item) {
      item.classList.toggle('is-done');
      this.updateStockButton();
      if (!await this.call({ op: 'toggle', id: item.dataset.id })) item.classList.toggle('is-done');
      this.updateStockButton();
    }

    async quantity(item, delta) {
      const out = item.querySelector('.pl-compra-qtd .elementor-heading-title') || item.querySelector('.pl-compra-qtd');
      const qtd = Math.min(99, Math.max(1, (parseInt(out.textContent, 10) || 1) + delta));
      if (String(qtd) === out.textContent.trim()) return;
      const before = out.textContent;
      out.textContent = qtd;
      if (!await this.call({ op: 'qty', id: item.dataset.id, qtd })) out.textContent = before;
    }

    async remove(item) {
      if (await this.call({ op: 'remove', id: item.dataset.id })) item.remove();
      this.updateStockButton();
    }

    async addSuggestion(item) {
      const nome = (item.querySelector('.pl-sugestao-nome') || item).textContent.trim();
      if (await this.call({ op: 'add', nome, qtd: 1 })) location.reload();
    }

    async toStock() {
      const data = await this.call({ op: 'to_stock' });
      if (!data) return;
      const r = data.estoque;
      let text = r.atualizados.length ? 'Estoque atualizado: ' + r.atualizados.join(', ') + '.' : 'Nenhum item marcado estava no estoque.';
      if (r.sem_cadastro.length) text += ' Não estão no estoque e continuam na lista: ' + r.sem_cadastro.join(', ') + '. Cadastre-os em “Adicionar item”.';
      await Dialog.alert({ title: 'Itens comprados', text });
      location.reload();
    }

    async clear() {
      const ok = await Dialog.confirm({
        title: 'Esvaziar a lista de compras?',
        text: 'Todos os itens da lista serão removidos, inclusive os já marcados. O estoque não é alterado.',
        ok: 'Esvaziar lista',
        danger: true
      });
      if (ok && await this.call({ op: 'clear_all' })) location.reload();
    }

    /** Compartilhar: menu nativo do celular; no computador, copia o texto. */
    async share() {
      const pending = this.$$('.e-loop-item').filter((i) => i.dataset.id && !i.classList.contains('is-done')).map((i) => {
        const nome = (i.querySelector('.pl-compra-nome') || i).textContent.trim();
        const qtd = parseInt((i.querySelector('.pl-compra-qtd') || {}).textContent, 10) || 1;
        return '- ' + nome + (qtd > 1 ? ' (' + qtd + ')' : '');
      });
      if (!pending.length) {
        Dialog.alert({ title: 'Lista de compras', text: 'A lista não tem itens pendentes para compartilhar.' });
        return;
      }
      const text = 'Lista de compras\n' + pending.join('\n');
      if (navigator.share) {
        navigator.share({ title: 'Lista de compras', text }).catch(() => {});
        return;
      }
      try {
        await navigator.clipboard.writeText(text);
        Dialog.alert({ title: 'Lista copiada', text: 'Cole onde quiser enviar.' });
      } catch (err) {
        Dialog.alert({ title: 'Copie a lista', text: 'Selecione o texto abaixo e copie (Ctrl+C).', copy: text, ok: 'Fechar' });
      }
    }
  }

  /* ---------- Assistente ---------- */

  /** Markdown simples da IA => HTML. Receita: "### Nome" + linhas até a próxima linha em branco. */
  class ReplyFormatter {
    static inline(s) {
      return s.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/(^|[^*])\*([^*\s][^*]*?)\*(?!\*)/g, '$1<em>$2</em>');
    }

    constructor() {
      this.html = '';
      this.para = [];
      this.items = [];
      this.recipe = null;
    }

    flushPara() {
      if (this.para.length) this.html += '<p>' + ReplyFormatter.inline(this.para.join('<br>')) + '</p>';
      this.para = [];
    }

    flushList() {
      if (this.items.length) this.html += '<ul>' + this.items.map((li) => '<li>' + ReplyFormatter.inline(li) + '</li>').join('') + '</ul>';
      this.items = [];
    }

    flushRecipe() {
      if (!this.recipe) return;
      this.html += '<div class="pl-receita"><strong>' + ReplyFormatter.inline(this.recipe.title) + '</strong>' +
        this.recipe.lines.map((l) => '<span>' + ReplyFormatter.inline(l) + '</span>').join('') + '</div>';
      this.recipe = null;
    }

    format(text) {
      esc(text).replace(/\r/g, '').split('\n').forEach((raw) => {
        let line = raw.trim().replace(/^&gt;\s?/, '');
        if (/^([-*_])\1{2,}$/.test(line)) line = '';
        const heading = line.match(/^#{1,4}\s+(.*)$/);
        const item = line.match(/^(?:[-*•]|\d+[.)])\s+(.*)$/);
        if (heading) {
          this.flushPara(); this.flushList(); this.flushRecipe();
          this.recipe = { title: heading[1].replace(/\*\*/g, ''), lines: [] };
        } else if (!line) {
          if (this.recipe && this.recipe.lines.length) this.flushRecipe();
          this.flushPara(); this.flushList();
        } else if (this.recipe) {
          this.recipe.lines.push(item ? '• ' + item[1] : line);
        } else if (item) {
          this.flushPara();
          this.items.push(item[1]);
        } else {
          this.flushList();
          this.para.push(line);
        }
      });
      this.flushPara(); this.flushList(); this.flushRecipe();
      return this.html;
    }
  }

  class AssistantChat extends Component {
    static selector = '.pl-chat';

    constructor(el) {
      super(el);
      this.api = new RestClient(config.rest.assistente);
      this.messages = this.$('.pl-chat-mensagens');
      this.form = this.$('.pl-chat-form form');
      this.field = this.form && this.form.querySelector('textarea, input[type="text"]');
      if (!this.messages || !this.form || !this.field) return;
      this.welcome = this.messages.innerHTML;
      this.history = [];
      this.busy = false;

      // Captura antes do envio do Elementor (o formulário não tem ação no servidor).
      this.form.addEventListener('submit', (e) => {
        e.preventDefault();
        e.stopImmediatePropagation();
        this.send(this.field.value);
      }, true);
      this.field.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
          e.preventDefault();
          this.send(this.field.value);
        }
      });
      el.addEventListener('click', (e) => {
        const chip = e.target.closest('.pl-chat-sugestao');
        if (chip) { e.preventDefault(); this.send(chip.textContent); return; }
        if (e.target.closest('.pl-chat-nova')) { e.preventDefault(); this.reset(); }
      });
    }

    add(cls, html) {
      const div = document.createElement('div');
      div.className = cls;
      div.innerHTML = html;
      this.messages.appendChild(div);
      div.scrollIntoView({ behavior: 'smooth', block: 'end' });
      return div;
    }

    async send(text) {
      text = (text || '').trim();
      if (!text || this.busy) return;
      this.add('pl-msg pl-msg--usuario', esc(text));
      this.history.push({ role: 'user', content: text });
      this.field.value = '';
      this.busy = true;
      const typing = this.add('pl-msg pl-msg--bot pl-digitando', '<p>Pensando na resposta<span>.</span><span>.</span><span>.</span></p>');
      try {
        const data = await this.api.post({ messages: this.history }, 'Não consegui responder agora. Tente de novo em instantes.');
        if (!data.reply) throw new Error('Não consegui responder agora. Tente de novo em instantes.');
        this.history.push({ role: 'assistant', content: data.reply });
        typing.remove();
        this.add('pl-msg pl-msg--bot', new ReplyFormatter().format(data.reply));
      } catch (err) {
        typing.remove();
        this.history.pop();
        this.add('pl-msg pl-msg--bot', '<p class="pl-c-red">' + esc(err.message) + '</p>');
      }
      this.busy = false;
      this.field.focus();
    }

    reset() {
      if (this.busy) return;
      this.history = [];
      this.messages.innerHTML = this.welcome;
      this.field.value = '';
      this.field.focus();
    }
  }

  /* ---------- Registro e montagem ---------- */

  class PantryList {
    static components = [];
    static mounted = new WeakMap();

    static register(...classes) {
      PantryList.components.push(...classes);
    }

    static mount(root = document) {
      PantryList.components.forEach((cls) => {
        const found = Array.from(root.querySelectorAll(cls.selector));
        if (root.matches && root.matches(cls.selector)) found.unshift(root);
        found.forEach((el) => {
          let done = PantryList.mounted.get(el);
          if (!done) PantryList.mounted.set(el, (done = new Set()));
          if (done.has(cls)) return;
          done.add(cls);
          new cls(el); // eslint-disable-line no-new
        });
      });
    }

    static start() {
      PantryList.mount(document);
      // No editor do Elementor cada widget é redesenhado sozinho: monta de novo nele.
      const hook = () => window.elementorFrontend.hooks.addAction('frontend/element_ready/global', ($el) => PantryList.mount($el[0]));
      if (window.elementorFrontend && window.elementorFrontend.hooks) hook();
      else window.addEventListener('elementor/frontend/init', hook);
    }
  }

  // DeleteCategory antes de ConfirmLink não importa: os seletores são diferentes.
  PantryList.register(ActiveNav, FilterChips, ConfirmLink, DeleteCategory, NotificationToggle, PasswordStrength, ItemForm, ShoppingList, AssistantChat);
  Object.assign(PantryList, { Component, RestClient, Dialog });
  window.PantryList = PantryList;

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', PantryList.start);
  else PantryList.start();
})();
