/* PMS Pretty Recipes — editor blocks: Recipe, Featured recipe, Recipes (lists), Recipe search. Rendered by PHP; no build step. */
(function (wp) {
  'use strict';
  if (!wp || !wp.blocks) return;
  var el = wp.element.createElement;
  var useState = wp.element.useState, useEffect = wp.element.useEffect;
  var __ = wp.i18n.__;
  var be = wp.blockEditor, c = wp.components;
  var SSR = wp.serverSideRender;
  var cfg = window.PMSRPBlocks || { styles: {}, orders: {}, taxonomies: {} };

  function options(map) { return Object.keys(map).map(function (k) { return { value: k, label: map[k] }; }); }

  /** Search field that finds published recipes by title. */
  function RecipePicker(props) {
    var _o = useState([]), list = _o[0], setList = _o[1];
    var _q = useState(''), query = _q[0], setQuery = _q[1];
    useEffect(function () {
      var path = '/wp/v2/pmsrp_recipe?per_page=20&status=publish&_fields=id,title' + (query ? '&search=' + encodeURIComponent(query) : '');
      var live = true;
      wp.apiFetch({ path: path }).then(function (rows) {
        if (!live) return;
        var out = rows.map(function (r) { return { value: String(r.id), label: (r.title && r.title.rendered ? r.title.rendered : '#' + r.id).replace(/<[^>]*>/g, '') }; });
        if (props.value && !out.some(function (o) { return o.value === String(props.value); })) {
          wp.apiFetch({ path: '/wp/v2/pmsrp_recipe/' + props.value + '?_fields=id,title' }).then(function (r) {
            if (live) setList(out.concat([{ value: String(r.id), label: r.title.rendered.replace(/<[^>]*>/g, '') }]));
          }).catch(function () { if (live) setList(out); });
        } else setList(out);
      }).catch(function () { if (live) setList([]); });
      return function () { live = false; };
    }, [query]);
    return el(c.ComboboxControl, {
      label: __('Recipe', 'pms-pretty-recipes'),
      help: __('Type to search your recipes.', 'pms-pretty-recipes'),
      value: props.value ? String(props.value) : null,
      options: list,
      onFilterValueChange: setQuery,
      onChange: function (v) { props.onChange(v ? parseInt(v, 10) : 0); },
      __next40pxDefaultSize: true,
      __nextHasNoMarginBottom: true
    });
  }

  function Preview(name, attributes) {
    return el('div', { className: 'pmsrp-block-preview' }, el(SSR, { block: name, attributes: attributes, httpMethod: 'POST' }));
  }

  function pickerBlock(name, extra) {
    return function (props) {
      var a = props.attributes, set = props.setAttributes;
      var blockProps = be.useBlockProps();
      var picker = el(RecipePicker, { value: a.id, onChange: function (id) { set({ id: id }); } });
      return el('div', blockProps,
        el(be.InspectorControls, null, el(c.PanelBody, { title: __('Settings', 'pms-pretty-recipes') }, picker, extra ? extra(a, set) : null)),
        a.id ? Preview(name, a) : el(c.Placeholder, { icon: 'carrot', label: name === 'pms-pretty-recipes/recipe' ? __('Recipe', 'pms-pretty-recipes') : __('Featured recipe', 'pms-pretty-recipes'), instructions: __('Choose the recipe to show.', 'pms-pretty-recipes') }, el('div', { style: { width: '100%', maxWidth: '420px' } }, picker))
      );
    };
  }

  wp.blocks.registerBlockType('pms-pretty-recipes/recipe', { edit: pickerBlock('pms-pretty-recipes/recipe'), save: function () { return null; } });

  wp.blocks.registerBlockType('pms-pretty-recipes/recipe-teaser', {
    edit: pickerBlock('pms-pretty-recipes/recipe-teaser', function (a, set) {
      return el(c.SelectControl, {
        label: __('Layout', 'pms-pretty-recipes'), value: a.layout, onChange: function (v) { set({ layout: v }); },
        options: [{ value: 'row', label: __('Photo beside the text', 'pms-pretty-recipes') }, { value: 'stack', label: __('Photo above the text', 'pms-pretty-recipes') }],
        __next40pxDefaultSize: true, __nextHasNoMarginBottom: true
      });
    }),
    save: function () { return null; }
  });

  /** Term choice for one taxonomy (dish, cuisine or diet). */
  function TermSelect(props) {
    var _t = useState([]), terms = _t[0], setTerms = _t[1];
    useEffect(function () {
      wp.apiFetch({ path: '/wp/v2/' + props.taxonomy + '?per_page=100&hide_empty=true&_fields=id,name' }).then(setTerms).catch(function () { setTerms([]); });
    }, [props.taxonomy]);
    return el(c.SelectControl, {
      label: props.label, value: String(props.value || 0),
      options: [{ value: '0', label: __('All', 'pms-pretty-recipes') }].concat(terms.map(function (t) { return { value: String(t.id), label: t.name.replace(/<[^>]*>/g, '') }; })),
      onChange: function (v) { props.onChange(parseInt(v, 10) || 0); },
      __next40pxDefaultSize: true, __nextHasNoMarginBottom: true
    });
  }

  wp.blocks.registerBlockType('pms-pretty-recipes/recipes', {
    edit: function (props) {
      var a = props.attributes, set = props.setAttributes;
      var blockProps = be.useBlockProps();
      var styles = options(cfg.styles);
      var taxes = Object.keys(cfg.taxonomies);
      return el('div', blockProps,
        el(be.InspectorControls, null,
          el(c.PanelBody, { title: __('Look', 'pms-pretty-recipes') },
            el(c.SelectControl, { label: __('Style', 'pms-pretty-recipes'), value: a.style, options: styles, onChange: function (v) { set({ style: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            (cfg.oneColumn || []).indexOf(a.style) === -1 ? el(c.RangeControl, { label: __('Columns', 'pms-pretty-recipes'), value: a.columns, min: 1, max: 4, onChange: function (v) { set({ columns: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }) : null,
            el(c.ToggleControl, { label: __('Show time, cuisine and servings', 'pms-pretty-recipes'), checked: a.meta, onChange: function (v) { set({ meta: v }); }, __nextHasNoMarginBottom: true })
          ),
          el(c.PanelBody, { title: __('Recipes', 'pms-pretty-recipes') },
            el(c.ToggleControl, { label: __('Use the page you are on (recipe archive and categories)', 'pms-pretty-recipes'), checked: a.inherit, onChange: function (v) { set({ inherit: v }); }, __nextHasNoMarginBottom: true }),
            a.inherit ? null : el(c.RangeControl, { label: __('Number of recipes', 'pms-pretty-recipes'), value: a.count, min: 1, max: 24, onChange: function (v) { set({ count: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            a.inherit ? null : el(c.SelectControl, { label: __('Order', 'pms-pretty-recipes'), value: a.order, options: options(cfg.orders), onChange: function (v) { set({ order: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            a.inherit ? null : taxes.map(function (tax) {
              return el(TermSelect, { key: tax, taxonomy: tax, label: cfg.taxonomies[tax], value: (a.terms || {})[tax], onChange: function (v) { var t = Object.assign({}, a.terms || {}); if (v) t[tax] = v; else delete t[tax]; set({ terms: t }); } });
            }),
            a.inherit ? null : el(c.ToggleControl, { label: __('Page numbers below the list', 'pms-pretty-recipes'), checked: a.pagination, onChange: function (v) { set({ pagination: v }); }, __nextHasNoMarginBottom: true }),
            a.inherit ? null : el(c.SelectControl, {
              label: __('Filter buttons above the list', 'pms-pretty-recipes'), value: a.filter,
              options: [{ value: '', label: __('None', 'pms-pretty-recipes') }].concat(taxes.map(function (t) { return { value: t, label: cfg.taxonomies[t] }; })),
              onChange: function (v) { set({ filter: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true
            })
          )
        ),
        Preview('pms-pretty-recipes/recipes', a)
      );
    },
    save: function () { return null; }
  });

  wp.blocks.registerBlockType('pms-pretty-recipes/search', {
    edit: function (props) {
      var a = props.attributes, set = props.setAttributes;
      var styles = [
        { value: 'rounded', label: __('Rounded', 'pms-pretty-recipes') },
        { value: 'pill', label: __('Pill', 'pms-pretty-recipes') },
        { value: 'square', label: __('Square', 'pms-pretty-recipes') },
        { value: 'minimal', label: __('Underline only', 'pms-pretty-recipes') }
      ];
      return el('div', be.useBlockProps ? be.useBlockProps() : {},
        el(be.InspectorControls, null,
          el(c.PanelBody, { title: __('Settings', 'pms-pretty-recipes') },
            el(c.SelectControl, { label: __('Style', 'pms-pretty-recipes'), value: a.style, options: styles, onChange: function (v) { set({ style: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            el(c.TextControl, { label: __('Placeholder text', 'pms-pretty-recipes'), help: __('Leave empty for “Search recipes…”.', 'pms-pretty-recipes'), value: a.placeholder, onChange: function (v) { set({ placeholder: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            el(c.TextControl, { label: __('Button text', 'pms-pretty-recipes'), value: a.button, onChange: function (v) { set({ button: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            el(c.RangeControl, { label: __('Number of suggestions', 'pms-pretty-recipes'), value: a.suggestions, min: 1, max: 10, onChange: function (v) { set({ suggestions: v }); }, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }),
            el(c.ToggleControl, { label: __('Show photos in suggestions', 'pms-pretty-recipes'), checked: a.images, onChange: function (v) { set({ images: v }); }, __nextHasNoMarginBottom: true })
          )
        ),
        Preview('pms-pretty-recipes/search', a)
      );
    },
    save: function () { return null; }
  });

  // Inside the editor preview, links do nothing (the list is only shown).
  document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('.pmsrp-block-preview a')) e.preventDefault();
  }, true);
})(window.wp);
