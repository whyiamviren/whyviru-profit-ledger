/* Marginly admin charts. No external requests. */
( function () {
	'use strict';
	function toggleCustom() {
		document.querySelectorAll( '.marginly-toolbar' ).forEach( function ( form ) {
			var sel = form.querySelector( '.marginly-range' );
			var custom = form.querySelector( '.marginly-custom' );
			if ( ! sel || ! custom ) {
				return;
			}
			var update = function () {
				custom.style.display = sel.value === 'custom' ? '' : 'none';
			};
			sel.addEventListener( 'change', update );
			update();
		} );
	}

	function money( d, opts ) {
		try {
			return new Intl.NumberFormat( d.locale, Object.assign( { style: 'currency', currency: d.currency, maximumFractionDigits: 0 }, opts || {} ) );
		} catch ( e ) {
			return { format: function ( v ) { return Math.round( v ); } };
		}
	}

	function charts() {
		if ( typeof window.Chart === 'undefined' ) {
			return;
		}
		var C = window.Chart;
		var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		C.defaults.font.family = '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
		C.defaults.color = '#6b7584';
		C.defaults.animation = reduce ? false : { duration: 450 };
		performance( C );
		donut( C );
	}

	/* Group [date, revenue, costs, profit] rows by day, ISO week or month. */
	function group( rows, gran ) {
		var map = {};
		var order = [];
		rows.forEach( function ( r ) {
			var key = r[ 0 ];
			if ( gran === 'month' ) {
				key = r[ 0 ].slice( 0, 7 );
			} else if ( gran === 'week' ) {
				var dt = new Date( r[ 0 ] + 'T00:00:00Z' );
				dt.setUTCDate( dt.getUTCDate() - ( ( dt.getUTCDay() + 6 ) % 7 ) );
				key = dt.toISOString().slice( 0, 10 );
			}
			if ( ! map[ key ] ) {
				map[ key ] = { key: key, rev: 0, cost: 0, profit: 0 };
				order.push( key );
			}
			map[ key ].rev += Number( r[ 1 ] );
			map[ key ].cost += Number( r[ 2 ] );
			map[ key ].profit += Number( r[ 3 ] );
		} );
		return order.map( function ( k ) {
			var b = map[ k ];
			b.margin = b.rev > 0 ? b.profit / b.rev * 100 : null;
			return b;
		} );
	}

	function performance( C ) {
		var d = window.marginlyDashboard;
		var el = document.getElementById( 'marginly-perf' );
		if ( ! d || ! el ) {
			return;
		}
		var fmt = money( d );
		var compact = money( d, { notation: 'compact', maximumFractionDigits: 1 } );
		var pct = function ( v ) { return v === null ? '' : Math.round( v ) + '%'; };
		var sel = document.getElementById( 'marginly-gran' );
		var dateFmt = function ( key, gran ) {
			try {
				if ( gran === 'month' ) {
					return new Intl.DateTimeFormat( d.locale, { month: 'short', year: '2-digit', timeZone: 'UTC' } ).format( new Date( key + '-01T00:00:00Z' ) );
				}
				return new Intl.DateTimeFormat( d.locale, { day: 'numeric', month: 'short', timeZone: 'UTC' } ).format( new Date( key + 'T00:00:00Z' ) );
			} catch ( e ) {
				return key;
			}
		};
		var buckets = [];
		var chart = new C( el, {
			type: 'bar',
			data: { labels: [], datasets: [
				{ type: 'line', label: d.labels.net_profit, data: [], yAxisID: 'y', stack: 'profit', borderColor: '#e3b505', backgroundColor: '#e3b505', borderWidth: 2, pointRadius: 0, pointHoverRadius: 4, tension: 0, order: 1 },
				{ type: 'line', label: d.labels.margin, data: [], yAxisID: 'y1', borderColor: '#e8743b', backgroundColor: '#e8743b', borderWidth: 1.5, borderDash: [ 4, 3 ], pointRadius: 0, pointHoverRadius: 4, tension: 0, spanGaps: true, order: 2 },
				{ label: d.labels.revenue, data: [], yAxisID: 'y', stack: 'money', backgroundColor: '#3fbf9b', borderRadius: 3, borderSkipped: false, maxBarThickness: 16, order: 3 },
				{ label: d.labels.costs, data: [], yAxisID: 'y', stack: 'money', backgroundColor: '#1e3a5f', borderRadius: 3, borderSkipped: false, maxBarThickness: 16, order: 4 }
			] },
			options: {
				maintainAspectRatio: false,
				interaction: { mode: 'index', intersect: false },
				plugins: {
					legend: { display: false },
					tooltip: {
						callbacks: {
							title: function ( items ) {
								var b = buckets[ items[ 0 ].dataIndex ];
								var g = sel ? sel.value : 'day';
								return g === 'week' ? d.labels.week_of.replace( '%s', dateFmt( b.key, 'day' ) ) : dateFmt( b.key, g );
							},
							label: function ( c ) {
								var b = buckets[ c.dataIndex ];
								var v = [ b.profit, b.margin, b.rev, b.cost ][ c.datasetIndex ];
								return ' ' + c.dataset.label + ': ' + ( c.datasetIndex === 1 ? ( v === null ? 'n/a' : v.toFixed( 1 ) + '%' ) : fmt.format( v ) );
							}
						}
					}
				},
				scales: {
					x: { stacked: true, grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 14 } },
					y: { stacked: true, grid: { color: '#eef1f4', drawTicks: false }, border: { display: false }, ticks: { padding: 8, callback: function ( v ) { return v < 0 ? '(' + compact.format( -v ) + ')' : compact.format( v ); } } },
					y1: { position: 'right', grid: { display: false }, border: { display: false }, ticks: { padding: 8, callback: pct } }
				}
			}
		} );
		var draw = function () {
			var g = sel ? sel.value : 'day';
			buckets = group( d.series, g );
			chart.data.labels = buckets.map( function ( b ) { return dateFmt( b.key, g ); } );
			// Align zero on both axes: the % axis uses the same up/down proportion as the money axis.
			var hi = 0;
			var lo = 0;
			var mHi = 0;
			buckets.forEach( function ( b ) {
				hi = Math.max( hi, b.rev, b.profit );
				lo = Math.min( lo, -b.cost, b.profit );
				if ( b.margin !== null ) {
					mHi = Math.max( mHi, b.margin );
				}
			} );
			// Round the money axis to clean steps, then give the % axis the same number of steps each side.
			var raw = ( ( hi > 0 ? hi : 1 ) - lo ) / 6;
			var mag = Math.pow( 10, Math.floor( Math.log10( raw ) ) );
			var step = [ 1, 2, 2.5, 5, 10 ].map( function ( k ) { return k * mag; } ).filter( function ( v ) { return v >= raw; } )[ 0 ];
			var up = Math.max( 1, Math.ceil( hi / step ) );
			var down = Math.ceil( -lo / step );
			var pStep = [ 25, 50, 100, 200, 500 ].filter( function ( v ) { return v * up >= Math.max( mHi, 50 ); } )[ 0 ] || 500;
			var pHi = pStep * up;
			var pLo = -pStep * down;
			chart.options.scales.y.min = -step * down;
			chart.options.scales.y.max = step * up;
			chart.options.scales.y.ticks.stepSize = step;
			chart.options.scales.y1.min = pLo;
			chart.options.scales.y1.max = pHi;
			chart.options.scales.y1.ticks.stepSize = pStep;
			chart.data.datasets[ 0 ].data = buckets.map( function ( b ) { return b.profit; } );
			chart.data.datasets[ 1 ].data = buckets.map( function ( b ) { return b.margin === null ? null : Math.max( pLo, Math.min( pHi, b.margin ) ); } );
			chart.data.datasets[ 2 ].data = buckets.map( function ( b ) { return b.rev; } );
			chart.data.datasets[ 3 ].data = buckets.map( function ( b ) { return -b.cost; } );
			chart.data.datasets[ 2 ].maxBarThickness = chart.data.datasets[ 3 ].maxBarThickness = g === 'day' ? 16 : 40;
			chart.update();
		};
		if ( sel ) {
			sel.addEventListener( 'change', draw );
		}
		draw();
	}

	function donut( C ) {
		var slices = window.marginlyCostBreakdown;
		var el = document.getElementById( 'marginly-donut' );
		if ( ! el || ! Array.isArray( slices ) || ! slices.length ) {
			return;
		}
		var d = window.marginlyDashboard || { locale: document.documentElement.lang || 'en', currency: 'USD' };
		var fmt = money( d, { maximumFractionDigits: 2 } );
		var outside = {
			id: 'marginlyOutsideLabels',
			afterDatasetsDraw: function ( chart ) {
				var ctx = chart.ctx;
				ctx.save();
				ctx.font = '12px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
				ctx.fillStyle = '#4a5565';
				chart.getDatasetMeta( 0 ).data.forEach( function ( arc, i ) {
					var s = slices[ i ];
					if ( s.pct < 3 ) {
						return;
					}
					var mid = ( arc.startAngle + arc.endAngle ) / 2;
					var r1 = arc.outerRadius + 4;
					var r2 = arc.outerRadius + 16;
					var cx = Math.cos( mid );
					var cy = Math.sin( mid );
					ctx.strokeStyle = '#c3cad3';
					ctx.beginPath();
					ctx.moveTo( arc.x + cx * r1, arc.y + cy * r1 );
					ctx.lineTo( arc.x + cx * r2, arc.y + cy * r2 );
					ctx.stroke();
					ctx.textAlign = cx >= 0 ? 'left' : 'right';
					ctx.textBaseline = 'middle';
					ctx.fillText( s.pct.toFixed( s.pct < 10 ? 2 : 1 ) + '%', arc.x + cx * ( r2 + 4 ), arc.y + cy * ( r2 + 2 ) );
				} );
				ctx.restore();
			}
		};
		new C( el, {
			type: 'doughnut',
			data: { labels: slices.map( function ( s ) { return s.label; } ), datasets: [ {
				data: slices.map( function ( s ) { return s.value; } ),
				backgroundColor: slices.map( function ( s ) { return s.color; } ),
				borderColor: '#fff',
				borderWidth: 2,
				hoverOffset: 4
			} ] },
			options: {
				maintainAspectRatio: false,
				cutout: '64%',
				layout: { padding: 34 },
				plugins: {
					legend: { display: false },
					tooltip: { callbacks: { label: function ( c ) { var s = slices[ c.dataIndex ]; return ' ' + fmt.format( s.value ) + ' (' + s.pct.toFixed( 1 ) + '%)'; } } }
				}
			},
			plugins: [ outside ]
		} );
	}

	/* Dashboard menus: one open at a time; close on outside click or Escape. */
	function menus() {
		var all = document.querySelectorAll( '.marginly-d-menu' );
		if ( ! all.length ) {
			return;
		}
		all.forEach( function ( m ) {
			m.addEventListener( 'toggle', function () {
				if ( m.open ) {
					all.forEach( function ( o ) { if ( o !== m ) { o.open = false; } } );
				}
			} );
		} );
		document.addEventListener( 'click', function ( e ) {
			all.forEach( function ( m ) { if ( m.open && ! m.contains( e.target ) ) { m.open = false; } } );
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Escape' ) {
				return;
			}
			all.forEach( function ( m ) {
				if ( m.open ) {
					m.open = false;
					m.querySelector( 'summary' ).focus();
				}
			} );
		} );
	}

	function costEditor() {
		var count = document.querySelector( '.marginly-savebar-count' );
		var inputs = document.querySelectorAll( '.marginly-cost-input' );
		var update = function () {
			var n = 0;
			inputs.forEach( function ( el ) {
				var changed = el.value !== el.dataset.original;
				el.classList.toggle( 'marginly-changed', changed );
				n += changed ? 1 : 0;
			} );
			if ( count ) {
				count.textContent = n ? count.dataset.some.replace( '%d', n ) : count.dataset.none;
				count.classList.toggle( 'has-changes', n > 0 );
			}
		};
		inputs.forEach( function ( el ) { el.addEventListener( 'input', update ); } );
	}

	function expenseForm() {
		var form = document.querySelector( '.marginly-expense-form' );
		if ( ! form ) {
			return;
		}
		var orderField = form.querySelector( '[data-show-when-scope="order"]' );
		var callout = form.querySelector( '[data-show-when-overlap]' );
		var cat = form.querySelector( 'select[name="category_id"]' );
		var sync = function () {
			var scope = form.querySelector( 'input[name="scope"]:checked' );
			var isOrder = scope && scope.value === 'order';
			orderField.hidden = ! isOrder;
			var opt = cat.options[ cat.selectedIndex ];
			callout.hidden = isOrder || ! opt || opt.dataset.overlap !== '1';
		};
		form.addEventListener( 'change', sync );
		sync();
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		toggleCustom();
		charts();
		menus();
		costEditor();
		expenseForm();
	} );
}() );
