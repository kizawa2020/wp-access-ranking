/* WP Access Ranking - 管理ランキングページ */
(function () {
	'use strict';

	var cfg = window.WAR_CFG || {};
	var PER_PAGE = 50; // 1ページあたりの表示件数。
	var state = { type: 'overall', start: '', end: '' };
	// ページネーション用: 直近の取得結果を保持し、ページ送りは再取得せずクライアントで分割。
	// allItems/allRanks = 取得全件とその全体順位。items/ranks = 検索フィルタ後(未検索なら全件と同一)。
	var pager = { allItems: [], allRanks: [], items: [], ranks: [], type: 'overall', page: 1 };
	// 表示ソート: field=ソート対象(__rank/posted/pv/posts), dir=asc|desc。null=既定(ランキング降順)。
	// タブ切替・再読込でリセットする。ソートは取得済み items に対しクライアント側で行い、
	// 各行の全体順位(ranks)は行とペアで並べ替える(= 順位列は常に全体順位を保持)。
	var sortState = null;
	var searchTerm = '';
	var categoryFilter = ''; // 選択中カテゴリ(空=全カテゴリ)。overall/mine のみ有効。
	var categoryTree = []; // サーバーから届くカテゴリ階層([{name,depth,parent}], 親→子順)。
	var postedInRangeOnly = false; // 「期間内に公開された記事のみ」トグル(発信記事数カードで切替)。
	var serverSummary = null; // サーバー返却の未絞り込みサマリー(絞り込み解除時に戻す基準)。
	var sourceCache = {}; // 記事別流入元のクライアントキャッシュ(key = path|start|end)。
	var searchCache = {}; // 記事別検索ワード(GSC)のクライアントキャッシュ(key = url|start|end)。
	var sourceCatCache = {}; // カテゴリ別流入元のクライアントキャッシュ(key = cat|start|end)。
	var searchCatCache = {}; // カテゴリ別検索ワード(GSC)のクライアントキャッシュ(key = cat|start|end)。
	var modalKey = null; // いまモーダルに表示中の流入元キー(null=閉じている)。
	var modalMode = 'post'; // 'post'=記事別 / 'category'=カテゴリ別。
	var modalCategory = ''; // カテゴリ別モーダルで表示中のカテゴリ名。
	var modalTitle = ''; // モーダルに表示中の記事タイトル。
	var modalUrl = ''; // モーダルに表示中の記事フル URL(検索ワード取得用)。
	var modalPath = ''; // モーダルに表示中の記事 pagePath(PV 推移の取得用)。
	var modalTab = 'detail'; // モーダルのタブ。'detail'=流入元・検索ワード / 'trend'=PV 推移。
	var trendGran = 'auto'; // PV 推移の粒度。'auto' または 'day' / 'week' / 'month'。
	var trendCache = {}; // PV 推移(日別)のクライアントキャッシュ(key = p|path|start|end または c|cat|start|end)。
	var trendView = null; // 描画中の PV 推移グラフの座標とデータ(ホバー表示用)。

	// カテゴリ選択プルダウンを使うタブか。
	// overall/mine = 記事をカテゴリで絞る。category_pv = カテゴリ行を階層で絞る。
	function usesCategoryFilter(type) {
		return type === 'overall' || type === 'mine' || type === 'category_pv';
	}

	// テキスト検索ボックスを使うタブか(category_pv はプルダウン選択に一本化するため使わない)。
	function usesTextSearch(type) {
		return type !== 'category_pv';
	}

	// タブ種別ごとの検索対象フィールド(部分一致・大文字小文字無視)。
	function searchKeysFor(type) {
		switch (type) {
			case 'author_pv':
			case 'author_posts': return ['author'];
			default: return ['title', 'author']; // overall / mine
		}
	}

	// タブに応じて検索ボックスの placeholder と表示可否を切り替える。
	function updateSearchPlaceholder() {
		var si = $('#war-search-input');
		var clearBtn = $('#war-search-clear');
		var label = document.querySelector('.war-search-label[for="war-search-input"]');
		var useText = usesTextSearch(state.type);
		if (si) {
			si.style.display = useText ? '' : 'none';
			var ph;
			switch (state.type) {
				case 'author_pv':
				case 'author_posts': ph = '投稿者名で絞り込み'; break;
				default: ph = '記事名・投稿者名で絞り込み';
			}
			si.setAttribute('placeholder', ph);
		}
		if (clearBtn) { clearBtn.style.display = useText ? '' : 'none'; }
		if (label) { label.style.display = useText ? '' : 'none'; }
	}

	function $(sel, ctx) { return (ctx || document).querySelector(sel); }
	function $all(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }

	function fmtDate(d) {
		var y = d.getFullYear();
		var m = ('0' + (d.getMonth() + 1)).slice(-2);
		var day = ('0' + d.getDate()).slice(-2);
		return y + '-' + m + '-' + day;
	}

	function setRange(kind) {
		var now = new Date();
		var start, end;
		if (kind === 'today') {
			start = new Date(now);
			end = new Date(now);
		} else if (kind === 'yesterday') {
			start = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
			end = new Date(start);
		} else if (kind === '7' || kind === '30') {
			end = new Date(now);
			start = new Date(now);
			start.setDate(start.getDate() - (parseInt(kind, 10) - 1));
		} else if (kind === 'this_month') {
			start = new Date(now.getFullYear(), now.getMonth(), 1);
			end = now;
		} else if (kind === 'last_month') {
			start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
			end = new Date(now.getFullYear(), now.getMonth(), 0); // 前月末日
		} else if (kind === 'this_year') {
			start = new Date(now.getFullYear(), 0, 1);
			end = now;
		} else if (kind === 'last_year') {
			start = new Date(now.getFullYear() - 1, 0, 1);
			end = new Date(now.getFullYear() - 1, 11, 31);
		}
		$('#war-start').value = fmtDate(start);
		$('#war-end').value = fmtDate(end);
		state.start = $('#war-start').value;
		state.end = $('#war-end').value;
	}

	function escapeHtml(s) {
		var d = document.createElement('div');
		d.textContent = (s === null || s === undefined) ? '' : String(s);
		return d.innerHTML;
	}

	function setStatus(msg, isError) {
		var el = $('#war-status');
		el.textContent = msg || '';
		el.className = 'war-status' + (isError ? ' war-error' : '');
	}

	function renderNote(type) {		var note = $('#war-note');
		if (type === 'category_pv') {
			note.style.display = '';
			note.textContent = '※ 1記事が複数カテゴリに属する場合、各カテゴリに全PVを計上（重複計上）します。カテゴリPVの合計は実PVと一致しません。';
		} else if (type === 'author_posts') {
			note.style.display = '';
			note.textContent = '※ 記事数は「選択範囲内に投稿された記事の本数」です（PVの閲覧期間とは軸が異なります）。';
		} else {
			note.style.display = 'none';
			note.textContent = '';
		}
	}

	function columnsFor(type) {
		switch (type) {
			case 'author_pv': return [
				{ h: '順位', rank: true, sort: '__rank' },
				{ h: '投稿者', k: 'author', sort: 'author' },
				{ h: '記事数', k: 'posts', num: true, sort: 'posts' },
				{ h: '合計PV', k: 'pv', num: true, sort: 'pv' }
			];
			case 'author_posts': return [
				{ h: '順位', rank: true, sort: '__rank' },
				{ h: '投稿者', k: 'author', sort: 'author' },
				{ h: '記事数', k: 'posts', num: true, sort: 'posts' }
			];
			case 'category_pv': return [
				{ h: '順位', rank: true, sort: '__rank' },
				{ h: 'カテゴリ', k: 'category' },
				{ h: '記事数', k: 'posts', num: true, sort: 'posts' },
				{ h: 'PV', k: 'pv', num: true, sort: 'pv' }
			];
			case 'mine': // 自分の記事(全行が同一投稿者なので投稿者ソートは不要)。
				return [
					{ h: '順位', rank: true, sort: '__rank' },
					{ h: '公開日', k: 'posted', sort: 'posted' },
					{ h: '投稿者', k: 'author' },
					{ h: '記事名', k: 'title' },
					{ h: 'URL', k: 'url', link: true },
					{ h: 'PV', k: 'pv', num: true, sort: 'pv' }
				];
			default: // overall
				return [
					{ h: '順位', rank: true, sort: '__rank' },
					{ h: '公開日', k: 'posted', sort: 'posted' },
					{ h: '投稿者', k: 'author', sort: 'author' },
					{ h: '記事名', k: 'title' },
					{ h: 'URL', k: 'url', link: true },
					{ h: 'PV', k: 'pv', num: true, sort: 'pv' }
				];
		}
	}

	// 順位付けの基準となる値のキー(タブ種別で変わる)。
	function rankMetric(type) {
		return (type === 'author_posts') ? 'posts' : 'pv';
	}

	function renderTable(type, items) {
		if (!items || !items.length) {
			pager.allItems = [];
			pager.allRanks = [];
			pager.items = [];
			pager.ranks = [];
			pager.type = type;
			pager.page = 1;
			$('#war-table').innerHTML = '<p>データがありません。</p>';
			rebuildCategoryOptions();
			updateSearchCount(0, 0);
			renderPager();
			return;
		}
		var metric = rankMetric(type);
		// 標準競技順位(1,2,2,4…): 同値は同順位、次は件数分飛ばす。
		// items は集計側で降順ソート済み前提。全件に対して一度だけ通し順位を計算する
		// (ページをまたいでも順位が連続する: 2ページ目は 51 位〜)。
		// 検索フィルタ時も、この「全体順位」をそのまま保持して表示する
		// (検索は絞り込みであり、ランキング順位を作り直すものではない)。
		var ranks = [];
		var prevVal = null;
		items.forEach(function (it, i) {
			var val = +it[metric] || 0;
			if (i === 0 || val !== prevVal) {
				ranks[i] = i + 1;
			} else {
				ranks[i] = ranks[i - 1];
			}
			prevVal = val;
		});

		pager.allItems = items;
		pager.allRanks = ranks;
		pager.type = type;
		rebuildCategoryOptions(); // 取得全件からカテゴリ選択肢を作る(overall/mine)。
		applyFilter(); // items/ranks を検索語+カテゴリで絞り、先頭ページを描画。
	}

	// 選択カテゴリ名とその全子孫カテゴリ名の集合を categoryTree から求める。
	// 親カテゴリを選んだとき category_pv タブで子孫カテゴリの行も含めるため。
	function categoryWithDescendants(name) {
		var result = {};
		result[name] = true;
		// parent 名をたどって子を集める(categoryTree は親→子順・name/parent を持つ)。
		var changed = true;
		while (changed) {
			changed = false;
			categoryTree.forEach(function (node) {
				if (node.parent && result[node.parent] && !result[node.name]) {
					result[node.name] = true;
					changed = true;
				}
			});
		}
		return result;
	}

	// 全体(allItems/allRanks)から検索語+カテゴリ+公開期間で絞り込んだ items/ranks を作り、先頭ページを描画する。
	// 絞り込んでも各行の順位(ranks)は全体順位のまま保持する。
	function applyFilter() {
		var type = pager.type;
		var term = (usesTextSearch(type) ? searchTerm.trim() : '').toLowerCase();
		var cat = usesCategoryFilter(type) ? categoryFilter : '';
		// 「期間内に公開された記事のみ」トグル(overall/mine のみ・記事行が posted を持つ)。
		var inRangeOnly = postedInRangeOnly && (type === 'overall' || type === 'mine');
		var all = pager.allItems;
		var allRanks = pager.allRanks;

		// category_pv で親カテゴリを選んだときの子孫集合(行の category 判定に使う)。
		var catSet = (cat && type === 'category_pv') ? categoryWithDescendants(cat) : null;

		if (!term && !cat && !inRangeOnly) {
			pager.items = all;
			pager.ranks = allRanks;
		} else {
			var keys = searchKeysFor(type);
			var items = [];
			var ranks = [];
			all.forEach(function (it, i) {
				// 文字検索(指定時のみ)。
				var hitTerm = !term || keys.some(function (k) {
					var v = it[k];
					return v && String(v).toLowerCase().indexOf(term) !== -1;
				});
				// カテゴリ一致(指定時のみ)。
				var hitCat = true;
				if (cat) {
					if (type === 'category_pv') {
						// 行=カテゴリ。選択カテゴリ or その子孫カテゴリの行か。
						hitCat = !!(it.category && catSet[it.category]);
					} else {
						// 行=記事。祖先展開済みの filter_cats に選択カテゴリを含むか。
						var catList = it.filter_cats || it.categories;
						hitCat = !!(catList && catList.indexOf(cat) !== -1);
					}
				}
				// 公開期間フィルタ(指定時のみ)。記事の公開日(posted=YYYY-MM-DD)が
				// 選択範囲 state.start〜state.end に含まれるか。
				var hitRange = true;
				if (inRangeOnly) {
					var d = it.posted ? String(it.posted).slice(0, 10) : '';
					hitRange = d && d >= state.start && d <= state.end;
				}
				if (hitTerm && hitCat && hitRange) {
					items.push(it);
					ranks.push(allRanks[i]); // 全体順位を引き継ぐ。
				}
			});
			pager.items = items;
			pager.ranks = ranks;
		}

		pager.page = 1;
		updateSearchCount(pager.items.length, all.length);
		// サマリーカード(総PV数・発信記事数)を現在の絞り込みに連動させる。
		refreshSummaryForFilter(type, term, cat, inRangeOnly);
		if (!pager.items.length) {
			var msg;
			if (inRangeOnly && (term || cat)) {
				msg = '期間内に公開された記事のうち、指定の条件に一致する行はありません。';
			} else if (inRangeOnly) {
				msg = 'この期間内に公開された記事はありません。';
			} else if (term && cat) {
				msg = '「' + escapeHtml(searchTerm) + '」かつカテゴリ「' + escapeHtml(cat) + '」に一致する行はありません。';
			} else if (cat) {
				msg = 'カテゴリ「' + escapeHtml(cat) + '」に一致する行はありません。';
			} else if (term) {
				msg = '「' + escapeHtml(searchTerm) + '」に一致する行はありません。';
			} else {
				msg = 'データがありません。';
			}
			$('#war-table').innerHTML = '<p>' + msg + '</p>';
			renderPager();
			return;
		}
		applySort();
		renderPage();
	}

	// 取得済みデータからカテゴリ選択肢を作り直す(overall/mine のみ)。
	// サーバーの category_tree(depth 付き)があれば階層インデントで並べ、
	// 親カテゴリも選択肢に出す(親を選ぶと子孫記事も含むフィルタになる)。
	// 無ければ記事の categories から平坦に生成(フォールバック)。
	function rebuildCategoryOptions() {
		var sel = $('#war-category-filter');
		var wrap = $('#war-category-wrap');
		if (!sel || !wrap) { return; }
		if (!usesCategoryFilter(pager.type)) {
			wrap.style.display = 'none';
			sel.innerHTML = '';
			categoryFilter = '';
			return;
		}
		wrap.style.display = '';

		var html = '<option value="">すべてのカテゴリ</option>';
		var validNames = {};

		if (categoryTree && categoryTree.length) {
			// 階層ツリー(親→子順)。depth 分だけ全角スペースでインデント。
			categoryTree.forEach(function (node) {
				var name = node.name;
				if (!name) { return; }
				validNames[name] = true;
				var indent = '';
				for (var d = 0; d < (node.depth || 0); d++) { indent += '　'; } // 全角スペース
				var prefix = (node.depth > 0) ? '└ ' : '';
				var safeVal = escapeHtml(name);
				var safeLabel = escapeHtml(indent + prefix + name);
				html += '<option value="' + safeVal + '">' + safeLabel + '</option>';
			});
		} else {
			// フォールバック: 記事の所属カテゴリから平坦に。
			var set = {};
			pager.allItems.forEach(function (it) {
				(it.categories || []).forEach(function (c) {
					if (c) { set[c] = true; }
				});
			});
			Object.keys(set).sort(function (a, b) {
				return a.localeCompare(b, 'ja');
			}).forEach(function (c) {
				validNames[c] = true;
				var safe = escapeHtml(c);
				html += '<option value="' + safe + '">' + safe + '</option>';
			});
		}

		sel.innerHTML = html;
		// 直前の選択が新しい選択肢に無ければリセット。
		if (categoryFilter && !validNames[categoryFilter]) {
			categoryFilter = '';
		}
		sel.value = categoryFilter;
	}

	// 検索結果件数の表示(検索語またはカテゴリ指定時のみ)。
	function updateSearchCount(shown, total) {
		var el = $('#war-search-count');
		if (!el) { return; }
		var inRangeActive = postedInRangeOnly && (pager.type === 'overall' || pager.type === 'mine');
		var active = searchTerm.trim() || (usesCategoryFilter(pager.type) && categoryFilter) || inRangeActive;
		if (active && total > 0) {
			el.textContent = total.toLocaleString() + ' 件中 ' + shown.toLocaleString() + ' 件に一致';
		} else {
			el.textContent = '';
		}
	}

	// ---------- 流入元ポップアップ(GA4) ----------

	// 記事パス+現在期間からキャッシュ/識別キーを作る。
	function sourceKeyFor(path) {
		if (!path) { return ''; }
		return path + '|' + state.start + '|' + state.end;
	}

	// カテゴリ名+現在期間からキャッシュ/識別キーを作る。
	function catKeyFor(cat) {
		if (!cat) { return ''; }
		return cat + '|' + state.start + '|' + state.end;
	}

	// 記事名ボタンにクリックイベントをバインド(renderPage 後に毎回呼ぶ)。
	function bindDrillToggles() {
		$all('#war-table .war-drill-toggle').forEach(function (btn) {
			if (btn.disabled) { return; }
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				openSourceModal(btn.getAttribute('data-path'), btn.getAttribute('data-title') || '', btn.getAttribute('data-url') || '');
			});
		});
		// カテゴリ行(category_pv)のドリルダウン。
		$all('#war-table .war-drill-cat').forEach(function (btn) {
			if (btn.disabled) { return; }
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				openCategoryModal(btn.getAttribute('data-cat') || '');
			});
		});
	}

	// 流入元(＋検索ワード)モーダルを開く。開くときは必要なら取得。
	function openSourceModal(path, title, url) {
		if (!path) { return; }
		var key = sourceKeyFor(path);
		modalMode = 'post';
		modalCategory = '';
		modalKey = key;
		modalTitle = title || '';
		modalUrl = url || '';
		modalPath = path;
		modalTab = 'detail';
		trendGran = 'auto';
		renderModal();
		// 流入元(GA4)。
		if (!(sourceCache[key] && !sourceCache[key].__loading && !sourceCache[key].__error)) {
			fetchSource(path, key);
		}
		// 検索ワード(GSC)。有効かつ記事 URL があるときのみ。
		if (cfg.gscEnabled && cfg.restSearch && modalUrl) {
			var skey = searchKeyFor(modalUrl);
			if (!(searchCache[skey] && !searchCache[skey].__loading && !searchCache[skey].__error)) {
				fetchSearchTerms(modalUrl, skey);
			}
		}
	}

	// カテゴリ別の流入元(＋検索ワード)モーダルを開く。
	function openCategoryModal(cat) {
		if (!cat) { return; }
		var key = catKeyFor(cat);
		modalMode = 'category';
		modalCategory = cat;
		modalKey = key;
		modalTitle = 'カテゴリ: ' + cat;
		modalUrl = '';
		modalPath = '';
		modalTab = 'detail';
		trendGran = 'auto';
		renderModal();
		// 流入元(GA4・カテゴリ配下まとめ)。
		if (!(sourceCatCache[key] && !sourceCatCache[key].__loading && !sourceCatCache[key].__error)) {
			fetchSourceCategory(cat, key);
		}
		// 検索ワード(GSC・カテゴリ配下まとめ)。有効なときのみ。
		if (cfg.gscEnabled && cfg.restSearchCat) {
			if (!(searchCatCache[key] && !searchCatCache[key].__loading && !searchCatCache[key].__error)) {
				fetchSearchCategory(cat, key);
			}
		}
	}

	// モーダルを閉じる。
	function closeSourceModal() {
		modalKey = null;
		modalMode = 'post';
		modalCategory = '';
		modalTitle = '';
		modalUrl = '';
		modalPath = '';
		modalTab = 'detail';
		trendView = null;
		var m = $('#war-source-modal');
		if (m) { m.parentNode.removeChild(m); }
		document.removeEventListener('keydown', onModalKeydown);
	}

	function onModalKeydown(e) {
		if (e.key === 'Escape' || e.key === 'Esc') { closeSourceModal(); }
	}

	// モーダル DOM を(再)描画する。body 直下に 1 つだけ置く。
	function renderModal() {
		var existing = $('#war-source-modal');
		if (existing) { existing.parentNode.removeChild(existing); }
		if (!modalKey) { return; }

		var period = (state.start && state.end) ? (state.start + ' 〜 ' + state.end) : '';
		var overlay = document.createElement('div');
		overlay.id = 'war-source-modal';
		overlay.className = 'war-modal-overlay';
		overlay.innerHTML =
			'<div class="war-modal" role="dialog" aria-modal="true" aria-label="流入元・検索ワード">' +
				'<div class="war-modal-header">' +
					'<div class="war-modal-titles">' +
						'<span class="war-modal-title">' + escapeHtml(modalTitle || '流入元') + '</span>' +
						(period ? '<span class="war-modal-period">' + escapeHtml(period) + '</span>' : '') +
					'</div>' +
					'<button type="button" class="war-modal-close" aria-label="閉じる">&times;</button>' +
				'</div>' +
				'<div class="war-modal-body">' + renderModalBody() + '</div>' +
			'</div>';
		document.body.appendChild(overlay);

		// オーバーレイ(パネル外)クリックで閉じる。
		overlay.addEventListener('click', function (e) {
			if (e.target === overlay) { closeSourceModal(); }
		});
		var closeBtn = overlay.querySelector('.war-modal-close');
		if (closeBtn) { closeBtn.addEventListener('click', function (e) { e.preventDefault(); closeSourceModal(); }); }
		// タブ・粒度ボタン(クリック)とグラフのホバー表示(ポインタ)。本文は差し替わるのでオーバーレイで委譲する。
		overlay.addEventListener('click', onModalClick);
		overlay.addEventListener('pointermove', onTrendPointer);
		document.addEventListener('keydown', onModalKeydown);
	}

	// モーダル内のタブ・粒度ボタンのクリック処理(委譲)。
	function onModalClick(e) {
		var el = (e.target && e.target.closest) ? e.target.closest('[data-war-tab],[data-war-gran]') : null;
		if (!el) { return; }
		e.preventDefault();
		var tab = el.getAttribute('data-war-tab');
		if (tab) {
			modalTab = (tab === 'trend') ? 'trend' : 'detail';
			if (modalTab === 'trend') { ensureTrend(); } // 開いたときに初めて取得する(遅延取得)。
			refreshModalBody();
			return;
		}
		var gran = el.getAttribute('data-war-gran');
		if (gran === 'day' || gran === 'week' || gran === 'month') {
			trendGran = gran; // 粒度の切替は取得済みの日別データを画面側で集計し直すだけ(再取得しない)。
			refreshModalBody();
		}
	}

	// モーダル上部のタブ(流入元・検索ワード / PV 推移)。PV 推移の REST が無い構成では出さない。
	function renderModalTabs() {
		var restTrend = (modalMode === 'category') ? cfg.restTrendCat : cfg.restTrend;
		if (!restTrend) { return ''; }
		function tabBtn(id, label) {
			var on = (modalTab === id);
			return '<button type="button" class="war-modal-tab' + (on ? ' war-modal-tab-active' : '') + '"' +
				' role="tab" aria-selected="' + (on ? 'true' : 'false') + '" data-war-tab="' + id + '">' + escapeHtml(label) + '</button>';
		}
		return '<div class="war-modal-tabs" role="tablist">' +
			tabBtn('detail', cfg.gscEnabled ? '流入元・検索ワード' : '流入元') +
			tabBtn('trend', 'PV 推移') +
			'</div>';
	}

	// モーダル本文。タブ + (流入元・検索ワードの 2 セクション | PV 推移)。
	function renderModalBody() {
		var tabs = renderModalTabs();
		if (modalTab === 'trend' && tabs) {
			return tabs + '<section class="war-modal-section">' + renderTrendBody() + '</section>';
		}
		if (modalMode === 'category') {
			var h = tabs + '<section class="war-modal-section">' + renderSourcePanelBody(modalKey, sourceCatCache) + '</section>';
			if (cfg.gscEnabled && cfg.restSearchCat) {
				h += '<section class="war-modal-section war-modal-section-search">' +
					renderSearchPanelBody(modalKey, searchCatCache) + '</section>';
			}
			return h;
		}
		var html = tabs + '<section class="war-modal-section">' + renderSourcePanelBody(modalKey, sourceCache) + '</section>';
		if (cfg.gscEnabled && cfg.restSearch && modalUrl) {
			html += '<section class="war-modal-section war-modal-section-search">' +
				renderSearchPanelBody(searchKeyFor(modalUrl), searchCache) + '</section>';
		}
		return html;
	}

	// /source を叩いて結果を sourceCache に格納し、開いていれば再描画。
	function fetchSource(path, key) {
		sourceCache[key] = { __loading: true };
		refreshModalBody();
		var url = cfg.restSource + '?path=' + encodeURIComponent(path) +
			'&start=' + encodeURIComponent(state.start) +
			'&end=' + encodeURIComponent(state.end);
		fetch(url, { headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				return r.json().then(function (j) { return { ok: r.ok, body: j }; });
			})
			.then(function (res) {
				if (!res.ok) {
					sourceCache[key] = { __error: (res.body && res.body.message) ? res.body.message : '取得に失敗しました。' };
				} else {
					sourceCache[key] = res.body;
				}
				refreshModalBody();
			})
			.catch(function (e) {
				sourceCache[key] = { __error: '取得に失敗しました: ' + e };
				refreshModalBody();
			});
	}

	// 検索ワード(GSC)のキャッシュ/識別キー(URL+期間)。
	function searchKeyFor(url) {
		if (!url) { return ''; }
		return url + '|' + state.start + '|' + state.end;
	}

	// /searchterms を叩いて searchCache に格納し、開いていれば再描画。
	function fetchSearchTerms(url, key) {
		searchCache[key] = { __loading: true };
		refreshModalBody();
		var u = cfg.restSearch + '?url=' + encodeURIComponent(url) +
			'&start=' + encodeURIComponent(state.start) +
			'&end=' + encodeURIComponent(state.end);
		fetch(u, { headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				return r.json().then(function (j) { return { ok: r.ok, body: j }; });
			})
			.then(function (res) {
				if (!res.ok) {
					searchCache[key] = { __error: (res.body && res.body.message) ? res.body.message : '取得に失敗しました。' };
				} else {
					searchCache[key] = res.body;
				}
				refreshModalBody();
			})
			.catch(function (e) {
				searchCache[key] = { __error: '取得に失敗しました: ' + e };
				refreshModalBody();
			});
	}

	// 開いているモーダルの本文を差し替える(両セクションまとめて)。
	function refreshModalBody() {
		if (!modalKey) { return; }
		var body = document.querySelector('#war-source-modal .war-modal-body');
		if (body) { body.innerHTML = renderModalBody(); }
	}

	// /source-category を叩いて sourceCatCache に格納し、開いていれば再描画。
	function fetchSourceCategory(cat, key) {
		sourceCatCache[key] = { __loading: true };
		refreshModalBody();
		var url = cfg.restSourceCat + '?cat=' + encodeURIComponent(cat) +
			'&start=' + encodeURIComponent(state.start) +
			'&end=' + encodeURIComponent(state.end);
		fetch(url, { headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				return r.json().then(function (j) { return { ok: r.ok, body: j }; });
			})
			.then(function (res) {
				if (!res.ok) {
					sourceCatCache[key] = { __error: (res.body && res.body.message) ? res.body.message : '取得に失敗しました。' };
				} else {
					sourceCatCache[key] = res.body;
				}
				refreshModalBody();
			})
			.catch(function (e) {
				sourceCatCache[key] = { __error: '取得に失敗しました: ' + e };
				refreshModalBody();
			});
	}

	// /searchterms-category を叩いて searchCatCache に格納し、開いていれば再描画。
	function fetchSearchCategory(cat, key) {
		searchCatCache[key] = { __loading: true };
		refreshModalBody();
		var u = cfg.restSearchCat + '?cat=' + encodeURIComponent(cat) +
			'&start=' + encodeURIComponent(state.start) +
			'&end=' + encodeURIComponent(state.end);
		fetch(u, { headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				return r.json().then(function (j) { return { ok: r.ok, body: j }; });
			})
			.then(function (res) {
				if (!res.ok) {
					searchCatCache[key] = { __error: (res.body && res.body.message) ? res.body.message : '取得に失敗しました。' };
				} else {
					searchCatCache[key] = res.body;
				}
				refreshModalBody();
			})
			.catch(function (e) {
				searchCatCache[key] = { __error: '取得に失敗しました: ' + e };
				refreshModalBody();
			});
	}

	// 流入元パネルの中身(流入元/合計/内訳 の表)を HTML 文字列で返す。
	function renderSourcePanelBody(key, cache) {
		var data = (cache || sourceCache)[key];
		if (!data || data.__loading) {
			return '<p class="war-source-loading">流入元を読み込み中…</p>';
		}
		if (data.__error) {
			return '<p class="war-source-error">' + escapeHtml(data.__error) + '</p>';
		}
		var channels = data.channels || [];
		if (!channels.length) {
			return '<p class="war-source-empty">この期間の流入元データはありません。</p>' + capNote(data);
		}
		var totalS = data.total_sessions || 0;
		var html = '<table class="war-source-table"><thead><tr>' +
			'<th class="war-src-col-ch">流入元</th>' +
			'<th class="war-src-col-sum">合計</th>' +
			'<th class="war-src-col-brk" colspan="2">内訳</th>' +
			'</tr></thead><tbody>';
		channels.forEach(function (ch) {
			var srcs = (ch.sources && ch.sources.length) ? ch.sources : [{ label: '—', sessions: ch.sessions || 0 }];
			var span = srcs.length;
			srcs.forEach(function (s, idx) {
				html += '<tr class="war-src-row' + (idx === 0 ? ' war-src-first' : '') + '">';
				if (idx === 0) {
					// チャネル名・合計はブロック先頭だけ(内訳が複数なら rowspan でまとめる)。
					html += '<td class="war-src-ch" rowspan="' + span + '">' + escapeHtml(ch.channel) + '</td>';
					html += '<td class="war-src-sum" rowspan="' + span + '">' + (ch.sessions || 0).toLocaleString() + '</td>';
				}
				html += '<td class="war-src-name">' + escapeHtml(s.label) + '</td>';
				html += '<td class="war-src-val">' + (s.sessions || 0).toLocaleString() + '</td>';
				html += '</tr>';
			});
		});
		html += '</tbody></table>';
		html += '<p class="war-source-foot">GA4・セッション数（合計 ' + totalS.toLocaleString() + '）</p>';
		html += capNote(data);
		return html;
	}

	// カテゴリ別モーダルで、対象記事数と cap 打ち切りの注記を返す(記事別では空)。
	function capNote(data) {
		if (!data || typeof data.post_count !== 'number') { return ''; }
		var msg = 'このカテゴリ配下 ' + data.post_count.toLocaleString() + ' 記事を合算';
		if (data.capped) {
			msg += '（多数のため一部記事に限定して集計）';
		}
		return '<p class="war-source-cap">' + escapeHtml(msg) + '</p>';
	}

	// 検索ワード(GSC)パネルの中身を HTML 文字列で返す。
	function renderSearchPanelBody(key, cache) {
		var data = (cache || searchCache)[key];
		var head = '<div class="war-search-head">検索ワード（GSC）</div>';
		if (!data || data.__loading) {
			return head + '<p class="war-source-loading">検索ワードを読み込み中…</p>';
		}
		if (data.__error) {
			return head + '<p class="war-source-error">' + escapeHtml(data.__error) + '</p>';
		}
		var queries = data.queries || [];
		if (!queries.length) {
			return head + '<p class="war-source-empty">この期間の検索ワードデータはありません（GSC は 2〜3 日遅れ・少数ワードは省略）。</p>' + capNote(data);
		}
		var html = head + '<table class="war-search-table"><thead><tr>' +
			'<th class="war-sq-word">検索ワード</th>' +
			'<th class="war-sq-num">クリック</th>' +
			'<th class="war-sq-num">表示回数</th>' +
			'<th class="war-sq-num">CTR</th>' +
			'<th class="war-sq-num">掲載順位</th>' +
			'</tr></thead><tbody>';
		queries.forEach(function (q) {
			var ctr = (typeof q.ctr === 'number') ? (q.ctr * 100).toFixed(1) + '%' : '';
			var pos = (typeof q.position === 'number') ? q.position.toFixed(1) : '';
			html += '<tr>' +
				'<td class="war-sq-word">' + escapeHtml(q.query) + '</td>' +
				'<td class="war-sq-num">' + (q.clicks || 0).toLocaleString() + '</td>' +
				'<td class="war-sq-num">' + (q.impressions || 0).toLocaleString() + '</td>' +
				'<td class="war-sq-num">' + ctr + '</td>' +
				'<td class="war-sq-num">' + pos + '</td>' +
				'</tr>';
		});
		html += '</tbody></table>';
		html += '<p class="war-source-foot">Google Search Console（上位 ' + queries.length + ' 語・2〜3 日遅れ／少数ワードは省略）</p>';
		html += capNote(data);
		html += gscPageNote(data);
		return html;
	}

	// カテゴリ別の検索ワードは記事ごとに GSC を呼ぶ都合で対象記事を上位 N 件に限定する。
	// その注記(記事別・限定なしでは空)。GSC_PAGE_LIMIT はサーバー側 WAR_GSC と一致。
	function gscPageNote(data) {
		if (!data || typeof data.post_count !== 'number') { return ''; }
		var limit = (typeof data.gsc_page_limit === 'number') ? data.gsc_page_limit : 0;
		if (limit > 0 && data.post_count > limit) {
			return '<p class="war-source-cap">※ 検索ワードは GSC の仕様上まとめ取得ができないため、対象記事の先頭 ' +
				limit.toLocaleString() + ' 件のみを合算しています（流入元より対象が狭くなります）。</p>';
		}
		return '';
	}

	// ---------- PV 推移(折れ線グラフ) ----------

	// 日付・粒度の集計・目盛りの計算(純粋関数)ここから。DOM に依存しない。
	function parseYmd(s) {
		var p = String(s).split('-');
		return Date.UTC(+p[0], +p[1] - 1, +p[2]);
	}

	function fmtYmd(ms) {
		var d = new Date(ms);
		return d.getUTCFullYear() + '-' + ('0' + (d.getUTCMonth() + 1)).slice(-2) + '-' + ('0' + d.getUTCDate()).slice(-2);
	}

	function addDaysYmd(s, n) {
		return fmtYmd(parseYmd(s) + n * 86400000);
	}

	// 'YYYY-MM' の月の日数。
	function daysInMonthOf(ym) {
		var p = String(ym).split('-');
		return new Date(Date.UTC(+p[0], +p[1], 0)).getUTCDate();
	}

	// 期間の日数から既定の粒度を決める(90 日前後まで=日、約 1 年まで=週、それ以上=月)。
	function trendAutoGran(dayCount) {
		if (dayCount <= 92) { return 'day'; }
		if (dayCount <= 400) { return 'week'; }
		return 'month';
	}

	// 日別の系列 [{d:'YYYY-MM-DD', pv}] を、日/週(月曜始まり)/月の単位に合算する。
	// 戻り値: [{key, pv, days, full}]。days=その単位に含まれる期間内の日数、full=その単位の本来の日数。
	function trendBucket(series, gran) {
		var out = [];
		var idx = {};
		series.forEach(function (row) {
			var key;
			var full;
			if (gran === 'week') {
				var ms = parseYmd(row.d);
				var dow = (new Date(ms).getUTCDay() + 6) % 7; // 月曜=0
				key = fmtYmd(ms - dow * 86400000);
				full = 7;
			} else if (gran === 'month') {
				key = String(row.d).slice(0, 7);
				full = daysInMonthOf(key);
			} else {
				key = row.d;
				full = 1;
			}
			if (!Object.prototype.hasOwnProperty.call(idx, key)) {
				idx[key] = out.length;
				out.push({ key: key, pv: 0, days: 0, full: full });
			}
			var b = out[idx[key]];
			b.pv += (+row.pv || 0);
			b.days += 1;
		});
		return out;
	}

	// 縦軸の目盛り幅(1, 2, 5 × 10^n のうち x 以上で最小のもの)。
	function trendNiceStep(x) {
		if (!(x > 1)) { return 1; }
		var p = Math.pow(10, Math.floor(Math.log(x) / Math.LN10));
		var m = x / p;
		var n = (m <= 1) ? 1 : ((m <= 2) ? 2 : ((m <= 5) ? 5 : 10));
		return n * p;
	}

	// ツールチップ・サマリー用の長いラベル。
	function trendLabel(b, gran) {
		if (gran === 'week') { return b.key + '〜' + addDaysYmd(b.key, 6).slice(5) + ' の週'; }
		if (gran === 'month') { return b.key.slice(0, 4) + '年' + (+b.key.slice(5, 7)) + '月'; }
		return b.key;
	}

	// 横軸の短いラベル。
	function trendTick(b, gran) {
		if (gran === 'month') { return b.key.slice(0, 4) + '/' + (+b.key.slice(5, 7)); }
		return (+b.key.slice(5, 7)) + '/' + (+b.key.slice(8, 10));
	}
	// 日付・粒度の集計・目盛りの計算(純粋関数)ここまで。

	// PV 推移のキャッシュキー(記事別='p|…' / カテゴリ別='c|…')。modalKey に期間が含まれる。
	function trendKeyFor() {
		return ((modalMode === 'category') ? 'c|' : 'p|') + modalKey;
	}

	// PV 推移タブを開いたときに取得する。取得中・取得済みなら何もしない(エラー時のみ再試行)。
	function ensureTrend() {
		var tkey = trendKeyFor();
		var c = trendCache[tkey];
		if (c && !c.__error) { return; }
		fetchTrend(tkey);
	}

	// /trend または /trend-category を叩いて trendCache に格納し、開いていれば再描画。
	function fetchTrend(tkey) {
		var base;
		var param;
		if (modalMode === 'category') {
			base = cfg.restTrendCat;
			param = 'cat=' + encodeURIComponent(modalCategory);
		} else {
			base = cfg.restTrend;
			param = 'path=' + encodeURIComponent(modalPath);
		}
		if (!base) { return; }
		trendCache[tkey] = { __loading: true };
		refreshModalBody();
		var u = base + (base.indexOf('?') === -1 ? '?' : '&') + param +
			'&start=' + encodeURIComponent(state.start) +
			'&end=' + encodeURIComponent(state.end);
		fetch(u, { headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				return r.json().then(function (j) { return { ok: r.ok, body: j }; });
			})
			.then(function (res) {
				if (!res.ok) {
					trendCache[tkey] = { __error: (res.body && res.body.message) ? res.body.message : '取得に失敗しました。' };
				} else {
					trendCache[tkey] = res.body;
				}
				refreshModalBody();
			})
			.catch(function (e) {
				trendCache[tkey] = { __error: '取得に失敗しました: ' + e };
				refreshModalBody();
			});
	}

	// PV 推移タブの中身(サマリー・粒度ボタン・折れ線グラフ・注記)。
	function renderTrendBody() {
		var data = trendCache[trendKeyFor()];
		if (!data || data.__loading) {
			return '<p class="war-source-loading">PV 推移を読み込み中…</p>';
		}
		if (data.__error) {
			return '<p class="war-source-error">' + escapeHtml(data.__error) + '</p>';
		}
		var series = data.series || [];
		if (!series.length) {
			return '<p class="war-source-empty">この期間の PV データはありません。</p>' + capNote(data);
		}
		var gran = (trendGran === 'auto') ? trendAutoGran(series.length) : trendGran;
		var pts = trendBucket(series, gran);
		var total = +data.total_pv || 0;
		var peak = pts[0];
		pts.forEach(function (p) { if (p.pv > peak.pv) { peak = p; } });
		var avg = total / series.length;
		var avgText = (avg >= 10 ? Math.round(avg) : Math.round(avg * 10) / 10).toLocaleString();
		var names = { day: '日', week: '週', month: '月' };
		var btns = ['day', 'week', 'month'].map(function (g) {
			return '<button type="button" class="war-trend-gran' + (g === gran ? ' war-trend-gran-active' : '') +
				'" data-war-gran="' + g + '">' + names[g] + '</button>';
		}).join('');

		var html = '<div class="war-trend-head">' +
			'<div class="war-trend-summary">' +
				'<span>合計 <strong>' + total.toLocaleString() + '</strong> PV</span>' +
				'<span>1 日平均 <strong>' + escapeHtml(avgText) + '</strong> PV</span>' +
				(peak.pv > 0 ? '<span>ピーク <strong>' + escapeHtml(trendLabel(peak, gran)) + '</strong>（' + peak.pv.toLocaleString() + ' PV）</span>' : '') +
			'</div>' +
			'<div class="war-trend-grans" role="group" aria-label="集計単位">' + btns + '</div>' +
			'</div>';
		html += renderTrendChart(pts, gran);
		html += '<p class="war-source-foot">GA4・PV（screenPageViews）。日付は GA4 プロパティのタイムゾーン。' +
			(gran === 'week' ? '週は月曜始まり。' : '') +
			'直近（特に今日）は集計の途中で、少なめに出ることがあります。</p>';
		html += capNote(data);
		return html;
	}

	// 折れ線グラフ(SVG)。外部ライブラリは使わない。座標は trendView に保持してホバー表示で使う。
	function renderTrendChart(pts, gran) {
		var W = 560;
		var H = 240;
		var n = pts.length;
		var maxPv = 0;
		pts.forEach(function (p) { if (p.pv > maxPv) { maxPv = p.pv; } });
		var step = (maxPv > 0) ? trendNiceStep(maxPv / 4) : 1;
		var yMax = (maxPv > 0) ? step * Math.ceil(maxPv / step) : 4;
		// 左余白は縦軸ラベル(桁区切り込み)の長さに合わせる。右余白は右端の横軸ラベルが切れない幅を取る。
		var ml = Math.max(40, Math.round(yMax.toLocaleString().length * 7 + 14));
		var mr = 26;
		var mt = 14;
		var mb = 30;
		var plotW = W - ml - mr;
		var plotH = H - mt - mb;
		function px(i) { return (n > 1) ? ml + plotW * i / (n - 1) : ml + plotW / 2; }
		function py(v) { return mt + plotH * (1 - v / yMax); }

		var xs = [];
		var ys = [];
		var i;
		for (i = 0; i < n; i++) {
			xs.push(px(i));
			ys.push(py(pts[i].pv));
		}

		var s = [];
		s.push('<svg class="war-trend-svg" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="PV 推移の折れ線グラフ">');
		// 横の目盛り線と縦軸ラベル。
		var v;
		for (v = 0; v <= yMax + 1e-9; v += step) {
			var gy = py(v).toFixed(1);
			s.push('<line class="war-trend-grid" x1="' + ml + '" x2="' + (W - mr) + '" y1="' + gy + '" y2="' + gy + '"/>');
			s.push('<text class="war-trend-axis" x="' + (ml - 6) + '" y="' + (+gy + 4) + '" text-anchor="end">' + escapeHtml(Math.round(v).toLocaleString()) + '</text>');
		}
		// 横軸ラベル(最大 6 個を等間隔に)。
		var k = Math.min(n, 6);
		var j;
		for (j = 0; j < k; j++) {
			var ti = (k > 1) ? Math.round(j * (n - 1) / (k - 1)) : 0;
			// 右端のラベルは右揃えにして、長いラベルでも枠から切れないようにする。
			var lastLabel = (k > 1 && j === k - 1);
			s.push('<text class="war-trend-axis" x="' + (lastLabel ? xs[ti] + 10 : xs[ti]).toFixed(1) + '" y="' + (H - 8) + '" text-anchor="' + (lastLabel ? 'end' : 'middle') + '">' + escapeHtml(trendTick(pts[ti], gran)) + '</text>');
		}
		// 折れ線と面。
		if (n > 1) {
			var d = '';
			for (i = 0; i < n; i++) {
				d += (i ? 'L' : 'M') + xs[i].toFixed(1) + ' ' + ys[i].toFixed(1) + ' ';
			}
			var base = py(0).toFixed(1);
			s.push('<path class="war-trend-area" d="' + d + 'L' + xs[n - 1].toFixed(1) + ' ' + base + ' L' + xs[0].toFixed(1) + ' ' + base + ' Z"/>');
			s.push('<path class="war-trend-line" d="' + d.replace(/\s+$/, '') + '"/>');
		}
		// 点(少ないときだけ)。
		if (n <= 62) {
			for (i = 0; i < n; i++) {
				s.push('<circle class="war-trend-pt" cx="' + xs[i].toFixed(1) + '" cy="' + ys[i].toFixed(1) + '" r="' + (n === 1 ? 4 : 2.5) + '"/>');
			}
		}
		// ホバー用の縦線と強調点(最初は非表示)。
		s.push('<line class="war-trend-cross" x1="0" x2="0" y1="' + mt + '" y2="' + (mt + plotH) + '" style="display:none"/>');
		s.push('<circle class="war-trend-dot" cx="0" cy="0" r="5" style="display:none"/>');
		s.push('</svg>');

		trendView = { gran: gran, pts: pts, xs: xs, ys: ys, W: W, ml: ml, plotW: plotW };
		return '<div class="war-trend-wrap">' + s.join('') + '<div class="war-trend-tip" style="display:none"></div></div>';
	}

	// グラフ上のポインタ位置に最も近い点を強調し、ツールチップを出す(モーダルのオーバーレイで委譲)。
	function onTrendPointer(e) {
		var svg = (e.target && e.target.closest) ? e.target.closest('.war-trend-svg') : null;
		var wrap = svg ? svg.parentNode : document.querySelector('#war-source-modal .war-trend-wrap');
		if (!wrap) { return; }
		var tip = wrap.querySelector('.war-trend-tip');
		var cross = wrap.querySelector('.war-trend-cross');
		var dot = wrap.querySelector('.war-trend-dot');
		if (!tip || !cross || !dot) { return; }
		var view = trendView;
		if (!svg || !view || !view.pts.length) {
			tip.style.display = 'none';
			cross.style.display = 'none';
			dot.style.display = 'none';
			return;
		}
		var rect = svg.getBoundingClientRect();
		if (!rect.width) { return; }
		var sx = (e.clientX - rect.left) * (view.W / rect.width);
		var n = view.pts.length;
		var i = (n > 1) ? Math.round((sx - view.ml) / view.plotW * (n - 1)) : 0;
		i = Math.max(0, Math.min(n - 1, i));
		var p = view.pts[i];
		var x = view.xs[i];
		cross.setAttribute('x1', x);
		cross.setAttribute('x2', x);
		cross.style.display = '';
		dot.setAttribute('cx', x);
		dot.setAttribute('cy', view.ys[i]);
		dot.style.display = '';
		var partial = (view.gran !== 'day' && p.days < p.full)
			? '<br><small>期間内 ' + p.days + ' 日分</small>' : '';
		tip.innerHTML = '<span class="war-trend-tip-label">' + escapeHtml(trendLabel(p, view.gran)) + '</span><br>' +
			'<strong>' + p.pv.toLocaleString() + '</strong> PV' + partial;
		tip.style.left = Math.max(14, Math.min(86, x / view.W * 100)) + '%';
		tip.style.display = 'block';
	}

	// 表示ソートを pager.items / pager.ranks に適用する(行と順位をペアで並べ替え)。
	// sortState が null のときは何もしない(= 絞り込み後のランキング降順のまま)。
	function applySort() {
		if (!sortState || !pager.items.length) { return; }
		var field = sortState.field;
		var dir = (sortState.dir === 'asc') ? 1 : -1;
		// items と ranks をペアにして安定ソート(同値は元の相対順を保持)。
		var pairs = pager.items.map(function (it, i) {
			return { it: it, rank: pager.ranks[i], i: i };
		});
		pairs.sort(function (a, b) {
			var va, vb;
			if (field === '__rank') {
				va = a.rank; vb = b.rank;
			} else if (field === 'posted') {
				va = a.it.posted ? String(a.it.posted) : '';
				vb = b.it.posted ? String(b.it.posted) : '';
			} else if (field === 'author') {
				// 投稿者名は文字列。日本語を考慮したロケール比較で並べ替える。
				va = a.it.author ? String(a.it.author) : '';
				vb = b.it.author ? String(b.it.author) : '';
				var c = va.localeCompare(vb, 'ja');
				if (c !== 0) { return c * dir; }
				return a.i - b.i; // 安定化(元順維持)。
			} else {
				// pv / posts は数値。
				va = +a.it[field] || 0;
				vb = +b.it[field] || 0;
			}
			if (va < vb) { return -1 * dir; }
			if (va > vb) { return 1 * dir; }
			return a.i - b.i; // 安定化(元順維持)。
		});
		pager.items = pairs.map(function (p) { return p.it; });
		pager.ranks = pairs.map(function (p) { return p.rank; });
	}

	// 列ヘッダのクリック/キーボードでソートを切り替える。
	function bindSortHeaders() {
		$all('#war-table th.war-sortable').forEach(function (th) {
			var field = th.getAttribute('data-sort');
			th.addEventListener('click', function (e) {
				e.preventDefault();
				onSortHeaderClick(field);
			});
			th.addEventListener('keydown', function (e) {
				if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
					e.preventDefault();
					onSortHeaderClick(field);
				}
			});
		});
	}

	// ソート対象列クリック: 同じ列なら方向トグル、別の列なら既定方向で開始。
	// タブ既定の並び(ユーザー未操作時のソート列と方向)。
	// サーバーはランク指標の降順で items を返すため、その指標列に初期の方向記号を出す。
	// author_posts は記事数、それ以外(overall/mine/author_pv/category_pv)は PV の降順。
	function defaultSortFor(type) {
		var field = (type === 'author_posts') ? 'posts' : 'pv';
		return { field: field, dir: 'desc' };
	}

	// 既定方向: 順位・公開日・投稿者は昇順、PV・記事数は降順(大きい順が自然)。
	function onSortHeaderClick(field) {
		// 現在の実効ソート(未操作時はタブ既定)を基準に、同じ列なら方向をトグルする。
		// これにより、初期に方向記号が出ている既定列を最初にクリックしても素直に反転する。
		var eff = sortState || defaultSortFor(pager.type);
		if (eff && eff.field === field) {
			sortState = { field: field, dir: (eff.dir === 'asc') ? 'desc' : 'asc' };
		} else {
			var defDir = (field === '__rank' || field === 'posted' || field === 'author') ? 'asc' : 'desc';
			sortState = { field: field, dir: defDir };
		}
		pager.page = 1; // 並べ替えたら先頭ページへ。
		applySort();
		renderPage();
	}

	// 現在ページ(pager.page)の 50 件だけを描画する。
	function renderPage() {
		var type = pager.type;
		var items = pager.items;
		var ranks = pager.ranks;
		var cols = columnsFor(type);
		var totalPages = Math.max(1, Math.ceil(items.length / PER_PAGE));
		if (pager.page > totalPages) { pager.page = totalPages; }
		if (pager.page < 1) { pager.page = 1; }
		var startIdx = (pager.page - 1) * PER_PAGE;
		var endIdx = Math.min(startIdx + PER_PAGE, items.length);

		// ユーザー未操作(sortState=null)でも、タブ既定のソート列には方向記号を出す。
		var effSort = sortState || defaultSortFor(type);
		var html = '<table class="wp-list-table widefat striped"><thead><tr>';
		cols.forEach(function (c) {
			var cls = (c.num ? 'war-num' : '');
			if (c.rank) { cls += (cls ? ' ' : '') + 'war-col-rank'; } // 順位列は狭い固定幅。
			if (c.sort) {
				// ソート対象列: クリック可能にし、現在(または既定)のソート方向を矢印で示す。
				var active = effSort && effSort.field === c.sort;
				var arrow = active ? (effSort.dir === 'asc' ? ' ▲' : ' ▼') : ' ⇅';
				cls += (cls ? ' ' : '') + 'war-sortable' + (active ? ' war-sorted' : '');
				html += '<th class="' + cls + '" data-sort="' + escapeHtml(c.sort) + '" role="button" tabindex="0" title="クリックで並べ替え">' +
					escapeHtml(c.h) + '<span class="war-sort-arrow" aria-hidden="true">' + arrow + '</span></th>';
			} else {
				html += '<th' + (cls ? ' class="' + cls + '"' : '') + '>' + escapeHtml(c.h) + '</th>';
			}
		});
		html += '</tr></thead><tbody>';
		var drillable = (type === 'overall' || type === 'mine') && cfg.restSource;
		var catDrillable = (type === 'category_pv') && cfg.restSourceCat;
		for (var i = startIdx; i < endIdx; i++) {
			var it = items[i];
			html += '<tr class="war-row">';
			cols.forEach(function (c) {
				if (c.rank) {
					html += '<td class="war-num war-col-rank">' + ranks[i] + '</td>';
				} else if (c.k === 'title' && drillable) {
					// 記事名クリックで流入元ポップアップを開く。
					var t = escapeHtml(it.title || '(無題)');
					var canDrill = it.path ? '' : ' war-drill-disabled';
					html += '<td class="war-title-cell">' +
						'<button type="button" class="war-drill-toggle' + canDrill + '"' +
						(it.path ? ' data-path="' + escapeHtml(it.path) + '" data-url="' + escapeHtml(it.url || '') + '" data-title="' + escapeHtml(it.title || '') + '"' : ' disabled') +
						' title="クリックで流入元を表示">' +
						'<span class="war-drill-icon" aria-hidden="true">📊</span>' +
						'<span class="war-drill-title">' + t + '</span>' +
						'</button></td>';
				} else if (c.k === 'category' && catDrillable) {
					// カテゴリ名クリックで、そのカテゴリ配下の流入元・検索ワードを表示。
					var cn = escapeHtml(it.category || '(未分類)');
					html += '<td class="war-title-cell">' +
						'<button type="button" class="war-drill-toggle war-drill-cat"' +
						' data-cat="' + escapeHtml(it.category || '') + '"' +
						' title="クリックでこのカテゴリの流入元を表示">' +
						'<span class="war-drill-icon" aria-hidden="true">📊</span>' +
						'<span class="war-drill-title">' + cn + '</span>' +
						'</button></td>';
				} else if (c.link) {
					var url = it[c.k] || '';
					if (url) {
						var safe = escapeHtml(url);
						html += '<td class="war-url"><a href="' + safe + '" target="_blank" rel="noopener">' + safe + '</a></td>';
					} else {
						html += '<td class="war-url"></td>';
					}
				} else if (c.num) {
					var v = it[c.k];
					v = (typeof v === 'number') ? v.toLocaleString() : (v || 0);
					html += '<td class="war-num">' + escapeHtml(v) + '</td>';
				} else {
					html += '<td>' + escapeHtml(it[c.k] || '') + '</td>';
				}
			});
			html += '</tr>';
		}
		html += '</tbody></table>';
		$('#war-table').innerHTML = html;
		bindDrillToggles();
		bindSortHeaders();
		renderPager();
	}

	// ページ送り UI。1 ページに収まるときは非表示。
	function renderPager() {
		var el = $('#war-pager');
		if (!el) { return; }
		var total = pager.items.length;
		var totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
		if (total === 0 || totalPages <= 1) {
			el.innerHTML = '';
			return;
		}
		var startIdx = (pager.page - 1) * PER_PAGE;
		var endIdx = Math.min(startIdx + PER_PAGE, total);
		var disabledPrev = (pager.page <= 1) ? ' disabled' : '';
		var disabledNext = (pager.page >= totalPages) ? ' disabled' : '';
		el.innerHTML =
			'<span class="war-pager-info">' +
				total.toLocaleString() + ' 件中 ' +
				(startIdx + 1).toLocaleString() + '〜' + endIdx.toLocaleString() + ' 位' +
			'</span>' +
			'<span class="war-pager-nav">' +
				'<button class="button" data-page="first"' + disabledPrev + '>&laquo; 先頭</button>' +
				'<button class="button" data-page="prev"' + disabledPrev + '>&lsaquo; 前へ</button>' +
				'<span class="war-pager-cur">' + pager.page + ' / ' + totalPages + ' ページ</span>' +
				'<button class="button" data-page="next"' + disabledNext + '>次へ &rsaquo;</button>' +
				'<button class="button" data-page="last"' + disabledNext + '>末尾 &raquo;</button>' +
			'</span>';

		$all('#war-pager button[data-page]').forEach(function (b) {
			b.addEventListener('click', function (e) {
				e.preventDefault();
				var act = b.getAttribute('data-page');
				if (act === 'first') { pager.page = 1; }
				else if (act === 'prev') { pager.page--; }
				else if (act === 'next') { pager.page++; }
				else if (act === 'last') { pager.page = totalPages; }
				renderPage();
				// テーブル先頭までスクロール。
				var t = $('#war-table');
				if (t && t.scrollIntoView) { t.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
			});
		});
	}

	function load() {
		if (!state.start || !state.end) {
			setStatus('日付範囲を指定してください。', true);
			return;
		}
		renderNote(state.type);
		updateCsvVisibility();
		updateSearchPlaceholder();
		setStatus('読み込み中…');
		renderSummary(null);
		$('#war-table').innerHTML = '';
		pager.allItems = [];
		pager.allRanks = [];
		pager.items = [];
		pager.ranks = [];
		pager.page = 1;
		sortState = null;
		categoryTree = [];
		closeSourceModal();
		updateSearchCount(0, 0);
		renderPager();

		// 取得は上位をまとめて1回(ページ送りは再取得せずクライアントで分割)。
		// 1600 記事規模でも PV のある公開記事を取りこぼさないよう上限を広く取る。
		var url = cfg.restRanking + '?type=' + encodeURIComponent(state.type) +
			'&start=' + encodeURIComponent(state.start) +
			'&end=' + encodeURIComponent(state.end) + '&limit=4000';

		fetch(url, { headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				return r.json().then(function (j) { return { ok: r.ok, body: j }; });
			})
			.then(function (res) {
				if (!res.ok) {
					var m = (res.body && res.body.message) ? res.body.message : 'エラーが発生しました。';
					setStatus(m, true);
					return;
				}
				setStatus(res.body.cached ? '（キャッシュ）' : '');
				serverSummary = res.body.summary || null;
				renderSummary(serverSummary);
				categoryTree = res.body.category_tree || [];
				renderTable(res.body.type, res.body.items);
			})
			.catch(function (e) { setStatus('取得に失敗しました: ' + e, true); });
	}

	function renderSummary(summary) {
		var el = $('#war-summary');
		if (!el) { return; }
		if (!summary) { el.innerHTML = ''; return; }
		var pv = (typeof summary.total_pv === 'number') ? summary.total_pv.toLocaleString() : summary.total_pv;
		var posts = (typeof summary.posts === 'number') ? summary.posts.toLocaleString() : summary.posts;
		// 発信記事数カードは overall/mine でクリック可能(期間内公開のみに絞り込むトグル)。
		var postsClickable = (state.type === 'overall' || state.type === 'mine');
		var postsCls = 'war-summary-card war-summary-posts'
			+ (postsClickable ? ' war-summary-clickable' : '')
			+ (postsClickable && postedInRangeOnly ? ' war-summary-active' : '');
		var postsSub = postsClickable
			? (postedInRangeOnly ? 'この期間に公開: 絞り込み中（クリックで解除）' : '期間内に公開（クリックで絞り込み）')
			: '期間内に公開';
		var pvSub = (state.type === 'mine') ? '自分の記事のみ' : '記事ページのみ';
		if (summary.scoped) { pvSub = '絞り込み中の合計'; } // カテゴリ/検索/期間で絞った数字。
		var html =
			'<div class="war-summary-card war-summary-pv">' +
				'<span class="war-summary-label">総PV数</span>' +
				'<span class="war-summary-value">' + escapeHtml(pv) + '</span>' +
				'<span class="war-summary-sub">' + escapeHtml(pvSub) + '</span>' +
			'</div>' +
			'<div class="' + postsCls + '"' + (postsClickable ? ' role="button" tabindex="0" title="クリックでこの期間に公開された記事だけに絞り込み"' : '') + '>' +
				'<span class="war-summary-label">発信記事数</span>' +
				'<span class="war-summary-value">' + escapeHtml(posts) + '<span class="war-summary-unit">件</span></span>' +
				'<span class="war-summary-sub">' + escapeHtml(postsSub) + '</span>' +
			'</div>';
		// サイト全体PV(参考値)。GA4 生データがある全体タブのみ表示。
		// 自分の記事タブでは「サイト全体」概念が意味を持たない(値は自分の記事PV合計=
		// 総PV数と同値)ため、重複・誤解を避けて非表示にする。
		if (state.type !== 'mine'
			&& summary.site_total_pv !== null && summary.site_total_pv !== undefined) {
			var sitePv = (typeof summary.site_total_pv === 'number')
				? summary.site_total_pv.toLocaleString()
				: summary.site_total_pv;
			html +=
				'<div class="war-summary-card war-summary-site">' +
					'<span class="war-summary-label">GA全体PV（参考）</span>' +
					'<span class="war-summary-value">' + escapeHtml(sitePv) + '</span>' +
					'<span class="war-summary-sub">トップ・一覧・固定ページ含む</span>' +
				'</div>';
		}
		el.innerHTML = html;
	}

	// 絞り込み(カテゴリ/検索/公開期間)に連動してサマリーカードを再計算する。
	// overall/mine で絞り込みが掛かっているときは、絞り込み後の行から
	// 総PV数(pv 合計)・発信記事数(期間内に公開された行数)を計算して差し替える。
	// 絞り込みが無ければサーバー返却の全体サマリーに戻す。
	function refreshSummaryForFilter(type, term, cat, inRangeOnly) {
		if (type !== 'overall' && type !== 'mine') { return; } // サマリーは overall/mine のみ。
		var filtered = !!(term || cat || inRangeOnly);
		if (!filtered) {
			renderSummary(serverSummary); // 絞り込み解除 → 全体の数字に戻す。
			return;
		}
		// 絞り込み後の行(pager.items)から集計。
		var totalPv = 0;
		var posts = 0;
		pager.items.forEach(function (it) {
			totalPv += (+it.pv || 0);
			// 発信記事数 = 期間内に公開された記事(posted が選択範囲内)。
			var d = it.posted ? String(it.posted).slice(0, 10) : '';
			if (d && d >= state.start && d <= state.end) { posts++; }
		});
		// 絞り込み中は「サイト全体PV(参考)」は意味を持たないため付けない(site_total_pv 省略)。
		renderSummary({ total_pv: totalPv, posts: posts, scoped: true });
	}

	// 発信記事数カードのクリック=「期間内に公開された記事のみ」トグル。
	function togglePostedInRange() {
		if (state.type !== 'overall' && state.type !== 'mine') { return; }
		if (!pager.allItems.length) { return; }
		postedInRangeOnly = !postedInRangeOnly;
		applyFilter();
		// カードの見た目(active クラス・サブ文言)を更新するため再描画。
		renderSummaryActiveState();
	}

	// 発信記事数カードの active 表示だけを更新する(値の再取得はしない)。
	function renderSummaryActiveState() {
		var card = document.querySelector('#war-summary .war-summary-posts');
		if (!card) { return; }
		var clickable = (state.type === 'overall' || state.type === 'mine');
		card.classList.toggle('war-summary-active', clickable && postedInRangeOnly);
		var sub = card.querySelector('.war-summary-sub');
		if (sub && clickable) {
			sub.textContent = postedInRangeOnly
				? 'この期間に公開: 絞り込み中（クリックで解除）'
				: '期間内に公開（クリックで絞り込み）';
		}
	}

	// CSV ボタンの表示/文言をロールと現在タブで出し分ける。
	// 管理者: 全タブで表示。非管理者(寄稿者等): 「自分の記事」タブのときだけ表示。
	function updateCsvVisibility() {
		var btn = $('#war-csv-view');
		var hint = $('#war-csv-hint');
		if (!btn) { return; }
		var isAdmin = !!cfg.isAdmin;
		var show = isAdmin || (state.type === 'mine');
		btn.style.display = show ? '' : 'none';
		if (hint) {
			if (!isAdmin && state.type === 'mine') {
				hint.style.display = '';
				hint.textContent = '自分の記事の一覧を CSV で保存できます。';
			} else {
				hint.style.display = 'none';
				hint.textContent = '';
			}
		}
	}

	function downloadCsv() {
		// 画面に表示中の内容(検索・カテゴリで絞り込んだ後の pager.items)を
		// そのまま CSV 化してクライアント側でダウンロードする。
		// サーバー再集計をやめ、画面の絞り込み結果と CSV を完全一致させる。
		if (!state.start || !state.end) {
			setStatus('日付範囲を指定してください。', true);
			return;
		}
		var items = pager.items || [];
		var ranks = pager.ranks || [];
		if (!items.length) {
			setStatus('ダウンロードできる行がありません。', true);
			return;
		}
		setStatus('CSV を生成中…');

		var spec = csvColumnsFor(pager.type); // {header:[], keys:[]}
		var lines = [];
		lines.push(spec.header.map(csvCell).join(','));
		items.forEach(function (it, i) {
			var row = spec.keys.map(function (k) {
				if (k === '__rank') { return ranks[i]; }
				var v = it[k];
				return (v === null || v === undefined) ? '' : v;
			});
			lines.push(row.map(csvCell).join(','));
		});
		var csv = lines.join('\r\n');

		// Excel 文字化け対策の UTF-8 BOM。
		var blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
		var name = csvFilename(pager.type, state.start, state.end);
		var a = document.createElement('a');
		var u = URL.createObjectURL(blob);
		a.href = u; a.download = name;
		document.body.appendChild(a); a.click();
		document.body.removeChild(a);
		URL.revokeObjectURL(u);
		setStatus('');
	}

	// kind ごとの CSV 列(ヘッダと行キー)。サーバーの WAR_CSV::to_rows と列順を合わせる。
	// '__rank' は表示中の順位(pager.ranks)を差し込む特別キー。
	function csvColumnsFor(type) {
		switch (type) {
			case 'author_pv':
				return { header: ['順位', '投稿者', '記事数', '合計PV'], keys: ['__rank', 'author', 'posts', 'pv'] };
			case 'author_posts':
				return { header: ['順位', '投稿者', '記事数'], keys: ['__rank', 'author', 'posts'] };
			case 'category_pv':
				return { header: ['順位', 'カテゴリ', '記事数', 'PV'], keys: ['__rank', 'category', 'posts', 'pv'] };
			default: // overall / mine
				return { header: ['順位', '公開日', '投稿者', '記事名', 'URL', 'PV'], keys: ['__rank', 'posted', 'author', 'title', 'url', 'pv'] };
		}
	}

	// CSV フィールドのエスケープ(カンマ・改行・ダブルクォートを含む場合は "" で囲む)。
	function csvCell(v) {
		var s = (v === null || v === undefined) ? '' : String(v);
		if (/[",\r\n]/.test(s)) {
			return '"' + s.replace(/"/g, '""') + '"';
		}
		return s;
	}

	// ダウンロードファイル名(kind_開始-終了.csv)。
	function csvFilename(type, start, end) {
		var s = String(start).replace(/-/g, '');
		var e = String(end).replace(/-/g, '');
		return type + '_' + s + '-' + e + '.csv';
	}

	function init() {
		// タブ切替。
		$all('.war-tabs .nav-tab').forEach(function (tab) {
			tab.addEventListener('click', function (e) {
				e.preventDefault();
				$all('.war-tabs .nav-tab').forEach(function (t) { t.classList.remove('nav-tab-active'); });
				tab.classList.add('nav-tab-active');
				state.type = tab.getAttribute('data-type');
				// タブで検索対象列・カテゴリ選択・公開期間トグルの有無が変わるため絞り込みはクリア。
				searchTerm = '';
				categoryFilter = '';
				postedInRangeOnly = false;
				closeSourceModal();
				var si = $('#war-search-input');
				if (si) { si.value = ''; }
				load();
			});
		});
		// クイック範囲。
		$all('.war-quick button').forEach(function (b) {
			b.addEventListener('click', function (e) {
				e.preventDefault();
				setRange(b.getAttribute('data-range'));
				load();
			});
		});
		// 手動の日付変更。
		$('#war-start').addEventListener('change', function () { state.start = this.value; });
		$('#war-end').addEventListener('change', function () { state.end = this.value; });
		$('#war-apply').addEventListener('click', function (e) { e.preventDefault(); load(); });
		// CSV(表示中の View をダウンロード)。
		var csvBtn = $('#war-csv-view');
		if (csvBtn) {
			csvBtn.addEventListener('click', function (e) {
				e.preventDefault();
				downloadCsv();
			});
		}
		// 検索(取得済み全件に対するクライアント側フィルタ。入力ごとに即時反映)。
		var searchInput = $('#war-search-input');
		if (searchInput) {
			searchInput.addEventListener('input', function () {
				searchTerm = this.value || '';
				// 取得が済んでいる場合のみ再フィルタ(allItems が空なら何もしない)。
				if (pager.allItems.length || searchTerm === '') {
					applyFilter();
				}
			});
		}
		var searchClear = $('#war-search-clear');
		if (searchClear) {
			searchClear.addEventListener('click', function (e) {
				e.preventDefault();
				searchTerm = '';
				if (searchInput) { searchInput.value = ''; searchInput.focus(); }
				applyFilter();
			});
		}
		// カテゴリ絞り込み(overall/mine のみ。取得済み行をカテゴリでフィルタ)。
		var categorySel = $('#war-category-filter');
		if (categorySel) {
			categorySel.addEventListener('change', function () {
				categoryFilter = this.value || '';
				if (pager.allItems.length || categoryFilter === '') {
					applyFilter();
				}
			});
		}
		// 発信記事数カードのクリック/Enter/Space = 期間内公開のみトグル(イベント委譲)。
		var summaryEl = $('#war-summary');
		if (summaryEl) {
			summaryEl.addEventListener('click', function (e) {
				var card = e.target.closest ? e.target.closest('.war-summary-posts') : null;
				if (card && card.classList.contains('war-summary-clickable')) {
					togglePostedInRange();
				}
			});
			summaryEl.addEventListener('keydown', function (e) {
				if (e.key !== 'Enter' && e.key !== ' ' && e.key !== 'Spacebar') { return; }
				var card = e.target.closest ? e.target.closest('.war-summary-posts') : null;
				if (card && card.classList.contains('war-summary-clickable')) {
					e.preventDefault();
					togglePostedInRange();
				}
			});
		}
		// 初期表示: 過去30日・全体。
		setRange('30');
		load();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
