/**
 * Useful Media Library: badges, filters, the "where it's used" panel and Replace.
 */
( function ( $, wp, D ) {
	'use strict';
	if ( ! D || ! wp ) {
		return;
	}
	var api = wp.apiFetch, V = wp.media && wp.media.view, cache = {}, gridFrame = null;

	/** Makes an element. Text is always text, never HTML. */
	function el( tag, attrs, kids ) {
		var n = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( 'on' === k.slice( 0, 2 ) ) {
				n.addEventListener( k.slice( 2 ), attrs[ k ] );
			} else if ( false !== attrs[ k ] && null !== attrs[ k ] ) {
				n.setAttribute( k, attrs[ k ] );
			}
		} );
		[].concat( undefined === kids ? [] : kids ).forEach( function ( c ) {
			if ( null !== c && false !== c && undefined !== c ) {
				n.appendChild( c.nodeType ? c : document.createTextNode( String( c ) ) );
			}
		} );
		return n;
	}
	function say( e ) {
		return ( e && e.message ) || 'Something went wrong. Try again.';
	}
	function pages( n, one, many ) {
		return n + ' ' + ( 1 === n ? one : many );
	}

	/* ---------- Checking the whole site ---------- */

	function check( out, btn ) {
		btn.disabled = true;
		out.textContent = 'Checking...';
		function next( start ) {
			return api( { path: '/uml/v1/check', method: 'POST', data: { start: start } } ).then( function ( s ) {
				if ( s.finished ) {
					out.textContent = 'Done.';
					window.location.reload();
					return;
				}
				out.textContent = 'Checking: ' + s.done + ' of ' + s.total + ' posts and pages';
				return next( false );
			} );
		}
		next( true ).catch( function ( e ) {
			btn.disabled = false;
			out.textContent = say( e );
		} );
	}

	$( function () {
		if ( ! document.body.classList.contains( 'upload-php' ) ) {
			return;
		}
		var after = document.querySelector( '.wrap .page-title-action' ) || document.querySelector( '.wrap h1' );
		if ( ! after ) {
			return;
		}
		var out = el( 'span', { 'class': 'uml-checked', role: 'status' }, D.checked ? 'Usage checked ' + D.checked : 'Usage not checked yet' );
		var btn = el( 'button', { type: 'button', 'class': 'page-title-action', onclick: function () {
			check( out, btn );
		} }, D.checked ? 'Check again' : 'Check now' );
		after.after( btn, out );
	} );

	/* ---------- The grid ---------- */

	$( document ).on( 'wp-media-grid-ready', function ( e, frame ) {
		gridFrame = frame;
	} );

	if ( D.grid && V && V.AttachmentsBrowser ) {
		var makeFilter = function ( id, prop, choices ) {
			return V.AttachmentFilters.extend( {
				id: id,
				createFilters: function () {
					var f = {};
					choices.forEach( function ( c, i ) {
						var props = {};
						props[ prop ] = c[ 0 ] || null;
						f[ c[ 0 ] || 'all' ] = { text: c[ 1 ], props: props, priority: 10 + i };
					} );
					this.filters = f;
				}
			} );
		};
		var UseFilter = makeFilter( 'uml-use', 'uml_use', D.uses ), SeenFilter = makeFilter( 'uml-seen', 'uml_seen', D.seen );
		var toolbar = V.AttachmentsBrowser.prototype.createToolbar;
		V.AttachmentsBrowser.prototype.createToolbar = function () {
			toolbar.apply( this, arguments );
			if ( ! this.controller.isModeActive( 'grid' ) ) {
				return;
			}
			this.collection.props.set( { uml: 1 }, { silent: true } ); // Search by page title too.
			var self = this;
			[ [ 'uml-use', UseFilter, 'Filter by usage', -73 ], [ 'uml-seen', SeenFilter, 'Filter by who sees it', -72 ] ].forEach( function ( f ) {
				self.toolbar.set( f[ 0 ] + '-label', new V.Label( { value: f[ 2 ], attributes: { 'for': f[ 0 ] }, priority: f[ 3 ] } ).render() );
				self.toolbar.set( f[ 0 ], new f[ 1 ]( { controller: self.controller, model: self.collection.props, priority: f[ 3 ] } ).render() );
			} );
		};

		var draw = V.Attachment.prototype.render;
		V.Attachment.prototype.render = function () {
			var r = draw.apply( this, arguments ), u = this.model.get( 'uml' );
			if ( D.badges && u && 'LI' === this.el.nodeName && this.controller.isModeActive( 'grid' ) ) {
				this.el.classList.add( 'uml-tile' );
				var box = this.el.querySelector( '.attachment-preview' );
				if ( box ) {
					if ( u.badge ) {
						box.appendChild( el( 'span', { 'class': 'uml-badge is-' + u.status }, u.badge ) );
					}
					if ( u.dup ) {
						box.appendChild( el( 'span', { 'class': 'uml-dup' }, 'Has a duplicate' ) );
					}
				}
				this.el.appendChild( el( 'span', { 'class': 'uml-cap' }, [
					el( 'span', { 'class': 'uml-name' }, this.model.get( 'title' ) || this.model.get( 'filename' ) || '' ),
					el( 'span', { 'class': 'uml-seen' }, u.seen )
				] ) );
			}
			return r;
		};

		var Two = V.Attachment.Details.TwoColumn, drawTwo = Two.prototype.render;
		Two.prototype.render = function () {
			var r = drawTwo.apply( this, arguments ), info = this.el.querySelector( '.attachment-info' ), id = this.model.get( 'id' );
			if ( info && id ) {
				var box = el( 'div', { 'class': 'uml-panel', 'data-uml': id } );
				info.insertBefore( box, info.firstChild );
				panel( box, id );
			}
			return r;
		};
	}

	/* ---------- The panel ---------- */

	function row( p, bare ) {
		return el( 'li', {}, [
			el( 'div', { 'class': 'uml-what' }, [
				el( 'strong', {}, p.title ),
				el( 'span', {}, [ p.type ].concat( p.how || [] ).filter( Boolean ).join( ', ' ) )
			] ),
			bare ? null : el( 'span', { 'class': 'uml-who' }, p.seen || '' ),
			el( 'span', { 'class': 'uml-go' }, [
				p.edit ? el( 'a', { href: p.edit }, 'Edit' ) : null,
				p.view ? el( 'a', { href: p.view, target: '_blank', rel: 'noopener' }, 'View' ) : null
			] )
		] );
	}

	/** A list that starts short. */
	function list( items, max, bare ) {
		var ul = el( 'ul', { 'class': 'uml-list' }, items.slice( 0, max ).map( function ( p ) {
			return row( p, bare );
		} ) );
		if ( items.length <= max ) {
			return [ ul ];
		}
		var more = el( 'button', { type: 'button', 'class': 'button-link', onclick: function () {
			items.slice( max ).forEach( function ( p ) {
				ul.appendChild( row( p, bare ) );
			} );
			more.remove();
		} }, 'Show the other ' + ( items.length - max ) );
		return [ ul, more ];
	}

	function part( title, note, kids ) {
		return el( 'section', {}, [ el( 'h3', {}, title ), note ? el( 'p', {}, note ) : null ].concat( kids || [] ) );
	}

	function panel( box, id, fresh ) {
		if ( cache[ id ] && ! fresh ) {
			fill( box, cache[ id ] );
			return;
		}
		if ( ! fresh ) {
			box.textContent = 'Looking up where this is used...';
		}
		api( { path: '/uml/v1/file/' + id } ).then( function ( d ) {
			cache[ id ] = d;
			fill( box, d );
		} ).catch( function ( e ) {
			box.textContent = say( e );
		} );
	}

	function fill( box, d ) {
		var kids = [];
		if ( ! d.checked ) {
			box.replaceChildren( part( 'Not checked yet', 'Go to the Media Library and press Check now.' ) );
			return;
		}
		if ( d.replaced ) {
			var undoBtn = el( 'button', { type: 'button', 'class': 'button', onclick: function () {
				undo( box, d, undoBtn );
			} }, 'Undo' );
			kids.push( el( 'div', { 'class': 'uml-note' }, [
				el( 'span', {}, ( 'old' === d.replaced.is ? 'Replaced by another file on ' : 'Put in place of another file on ' ) + d.replaced.when + '.' ),
				undoBtn
			] ) );
		}
		if ( d.live.length ) {
			kids.push( part( 'In use in ' + pages( d.live.length, 'place', 'places' ), '', list( d.live, 8 ) ) );
		} else {
			kids.push( part( d.old.length ? 'Not on any page now' : 'No use found', d.old.length ? '' : 'Looked in pages, custom fields, settings, MilesPress and the theme. A link from another website or an old email would not show here.' ) );
		}
		if ( d.live.length ) {
			kids.push( d.replace ? el( 'p', { 'class': 'uml-why' }, d.replace ) : el( 'section', { 'class': 'uml-swap' }, [
				el( 'h3', {}, 'Got a newer version?' ),
				el( 'p', {}, 'Swap it in everywhere at once. You see every change first, and you can undo it.' ),
				el( 'button', { type: 'button', 'class': 'button button-primary', onclick: function () {
					pick( box, d );
				} }, 'Replace this file everywhere' )
			] ) );
		}
		if ( d.links.length ) {
			kids.push( part( pages( d.links.length, 'page links', 'pages link' ) + ' to ' + ( 1 === d.live.length ? 'that page' : 'those pages' ), '', list( d.links, 4, true ) ) );
		}
		if ( d.old.length ) {
			kids.push( part( 'Old leftovers', 'Still named here, but visitors never see it.', list( d.old, 3, true ) ) );
		}
		if ( d.dups.length ) {
			kids.push( part( 1 === d.dups.length ? 'There is another copy' : 'There are ' + d.dups.length + ' other copies', 'Exactly the same file.', [ el( 'ul', { 'class': 'uml-list' }, d.dups.map( function ( c ) {
				return el( 'li', {}, [
					el( 'div', { 'class': 'uml-what' }, [ el( 'strong', {}, c.file ), el( 'span', {}, 'ID ' + c.id + ', ' + ( 'live' === c.status ? 'in use, ' + c.badge : c.badge.toLowerCase() ) ) ] ),
					el( 'span', { 'class': 'uml-go' }, el( 'a', { href: c.edit }, 'Open' ) )
				] );
			} ) ) ] ) );
		}
		box.replaceChildren.apply( box, kids );
	}

	/* ---------- Replace ---------- */

	function refresh( box, d, ids ) {
		cache = {};
		panel( box, d.id, true );
		ids.forEach( function ( id ) {
			if ( D.grid && wp.media.attachment( id ) ) {
				wp.media.attachment( id ).fetch();
			}
		} );
	}

	function undo( box, d, btn ) {
		if ( ! window.confirm( 'Put the old file back everywhere it was?' ) ) {
			return;
		}
		btn.disabled = true;
		api( { path: '/uml/v1/undo/' + d.replaced.log, method: 'POST' } ).then( function ( r ) {
			if ( r.left.length ) {
				window.alert( 'Put back, except here, where something changed since: ' + r.left.join( ', ' ) );
			}
			refresh( box, d, [ d.id ] );
		} ).catch( function ( e ) {
			btn.disabled = false;
			window.alert( say( e ) );
		} );
	}

	function pick( box, d ) {
		var m = wp.media.attachment( d.id );
		$.when( m.get( 'type' ) ? m : m.fetch() ).always( function () {
			var type = m.get( 'type' );
			var frame = wp.media( {
				title: 'Pick the new file, or upload it',
				multiple: false,
				library: { type: 'application' === type ? m.get( 'mime' ) : type },
				button: { text: 'Use this file' }
			} );
			frame.on( 'select', function () {
				var a = frame.state().get( 'selection' ).first();
				if ( a ) {
					ask( box, d, a.get( 'id' ), m.get( 'title' ) );
				}
			} );
			frame.open();
		} );
	}

	function ask( box, d, id, title ) {
		api( { path: '/uml/v1/replace?old=' + d.id + '&new=' + id } ).then( function ( p ) {
			var err = el( 'p', { 'class': 'uml-err', role: 'alert' } ), go;
			var ticks = p.change.map( function ( c ) {
				return el( 'input', { type: 'checkbox', value: c.key, checked: 'checked', onchange: count } );
			} );
			function picked() {
				return ticks.filter( function ( t ) {
					return t.checked;
				} ).map( function ( t ) {
					return t.value;
				} );
			}
			function count() {
				var n = picked().length;
				go.disabled = ! n;
				go.textContent = 'Replace in ' + pages( n, 'place', 'places' );
			}
			function names( items ) {
				return items.map( function ( i ) {
					return i.title + ( i.type ? ' (' + i.type + ')' : '' );
				} ).join( ', ' );
			}
			var same = [];
			if ( p.links ) {
				same.push( el( 'li', {}, 'The ' + pages( p.links, 'page that links', 'pages that link' ) + ' to these. The links keep working.' ) );
			}
			if ( p.sent.length ) {
				same.push( el( 'li', {}, 'Emails already sent: ' + names( p.sent ) + '.' ) );
			}
			if ( p.old ) {
				same.push( el( 'li', {}, 'The old leftovers. Visitors never see them.' ) );
			}
			same.push( el( 'li', {}, 'The old file. It stays in your library until you delete it, and links to it from other websites still open it.' ) );
			go = el( 'button', { type: 'button', 'class': 'button button-primary', onclick: function () {
				go.disabled = true;
				go.textContent = 'Replacing...';
				err.textContent = '';
				api( { path: '/uml/v1/replace', method: 'POST', data: { old: d.id, 'new': id, places: picked() } } ).then( function ( r ) {
					box2.close();
					if ( r.trouble.length ) {
						window.alert( 'Check these by hand, they did not save as expected: ' + r.trouble.join( ', ' ) );
					}
					refresh( box, d, [ d.id, id ] );
				} ).catch( function ( e ) {
					err.textContent = say( e );
					count();
				} );
			} } );
			var box2 = el( 'dialog', { 'class': 'uml-dialog', 'aria-labelledby': 'uml-dialog-title', onclose: function () {
				box2.remove();
			}, onkeydown: function ( e ) {
				e.stopPropagation(); // Escape closes this, not the panel under it.
			} }, [
				el( 'h2', { id: 'uml-dialog-title' }, 'Replace ' + ( title || 'this file' ) + ' everywhere' ),
				el( 'div', { 'class': 'uml-body' }, [
					el( 'h3', {}, 'New file' ),
					el( 'div', { 'class': 'uml-new' }, [ el( 'strong', {}, p[ 'new' ].name ), el( 'button', { type: 'button', 'class': 'button', onclick: function () {
						box2.close();
						pick( box, d );
					} }, 'Pick another' ) ] ),
					el( 'h3', {}, 'What will change' ),
					p.change.length ? el( 'ul', { 'class': 'uml-ticks' }, p.change.map( function ( c, i ) {
						return el( 'li', {}, el( 'label', {}, [ ticks[ i ], el( 'span', {}, [ el( 'strong', {}, c.title ), el( 'span', {}, [ c.type ].concat( c.how ).filter( Boolean ).join( ', ' ) ) ] ) ] ) );
					} ) ) : el( 'p', {}, 'Nothing that can be changed from here.' ),
					p.hand.length ? el( 'p', { 'class': 'uml-hand' }, 'Change by hand: ' + names( p.hand ) + '.' ) : null,
					el( 'h3', {}, 'What stays the same' ),
					el( 'ul', { 'class': 'uml-same' }, same ),
					el( 'p', { 'class': 'uml-info' }, 'You can undo this from this file or the new one.' ),
					err
				] ),
				el( 'div', { 'class': 'uml-foot' }, [ el( 'button', { type: 'button', 'class': 'button', onclick: function () {
					box2.close();
				} }, 'Cancel' ), go ] )
			] );
			count();
			document.body.appendChild( box2 );
			box2.showModal();
		} ).catch( function ( e ) {
			window.alert( say( e ) );
		} );
	}

	/* ---------- Deleting ---------- */

	var words = V && V.l10n, plain = words ? { one: words.warnDelete, many: words.warnBulkDelete } : {};

	function warn( n ) {
		return 'This file is in use in ' + pages( n, 'place', 'places' ) + '. Deleting it leaves a gap there.\n\nDelete it for good anyway?';
	}

	// Runs before WordPress asks its own question, and puts the facts in it.
	document.addEventListener( 'click', function ( e ) {
		var t = e.target.closest ? e.target : null, n = 0;
		if ( ! t ) {
			return;
		}
		if ( words && t.closest( '.attachment-details .delete-attachment' ) ) {
			var id = t.closest( '.attachment-details' ).querySelector( '[data-uml]' );
			var u = id && wp.media.attachment( Number( id.dataset.uml ) ).get( 'uml' );
			words.warnDelete = u && u.places ? warn( u.places ) : plain.one;
		} else if ( words && t.closest( '.delete-selected-button' ) && gridFrame ) {
			gridFrame.state().get( 'selection' ).each( function ( m ) {
				n += ( m.get( 'uml' ) || {} ).places ? 1 : 0;
			} );
			words.warnBulkDelete = n ? pages( n, 'of these files is', 'of these files are' ) + ' in use. Deleting leaves gaps on those pages.\n\nDelete for good anyway?' : plain.many;
		} else if ( window.showNotice && ( t.closest( 'a.submitdelete' ) || ( t.closest( '#doaction' ) && 'delete' === $( '#bulk-action-selector-top' ).val() ) || ( t.closest( '#doaction2' ) && 'delete' === $( '#bulk-action-selector-bottom' ).val() ) ) ) {
			var link = t.closest( 'a.submitdelete' ), rows = link ? [ link.closest( 'tr' ) ] : [].map.call( document.querySelectorAll( '#the-list input[name="media[]"]:checked' ), function ( c ) {
				return c.closest( 'tr' );
			} );
			var single = 0;
			rows.forEach( function ( r ) {
				var b = r && r.querySelector( '.uml-badge' ), k = b ? Number( b.dataset.places ) : 0;
				if ( ! r && cache[ $( '[data-uml]' ).data( 'uml' ) ] ) {
					k = cache[ $( '[data-uml]' ).data( 'uml' ) ].live.length;
				}
				n += k ? 1 : 0;
				single = k;
			} );
			if ( n ) {
				if ( ! window.confirm( link ? warn( single ) : pages( n, 'of these files is', 'of these files are' ) + ' in use. Deleting leaves gaps on those pages.\n\nDelete for good anyway?' ) ) {
					e.preventDefault();
					e.stopImmediatePropagation();
					return;
				}
				var was = window.showNotice.warn; // Already asked.
				window.showNotice.warn = function () {
					return true;
				};
				setTimeout( function () {
					window.showNotice.warn = was;
				}, 0 );
			}
		}
	}, true );

	/* ---------- The file's own edit screen ---------- */

	$( function () {
		document.querySelectorAll( '#uml .uml-panel' ).forEach( function ( b ) {
			panel( b, Number( b.dataset.uml ) );
		} );
	} );
}( window.jQuery, window.wp, window.umlData ) );
