// Run: node --test tests/Frontend/course-builder-publish-date.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs
	.readFileSync( path.resolve( __dirname, '../../assets/src/js/frontend/course-builder/builder-course/builder-edit-course.js' ), 'utf8' )
	.replace( /^import .*$/gm, '' )
	.replace( /export class/g, 'class' );

// Now is 16:30 on a UTC+7 site, whatever the browser timezone is.
class FakeDate extends Date {
	static now() {
		return Date.parse( '2026-12-23T09:30:00Z' );
	}
}

function labelFor( value ) {
	const { document } = new JSDOM(
		`<label id="cb-course-publish-date-label" data-scheduled-label="Lên lịch" data-published-label="Đã đăng"></label>
		<input type="datetime-local" id="cb-course-publish-date" value="${ value }" data-utc-offset="25200">`
	).window;
	const context = { document, Date: FakeDate };
	vm.createContext( context );
	vm.runInContext( `${ source }; BuilderEditCourse.prototype.syncPublishDateLabel();`, context );
	return document.querySelector( 'label' ).textContent;
}

test( 'publish date label compares in the site timezone and keeps the translation', () => {
	assert.equal( labelFor( '2026-12-23T16:20' ), 'Đã đăng' );
	assert.equal( labelFor( '2026-12-23T16:40' ), 'Lên lịch' );
	assert.equal( labelFor( '' ), 'Đã đăng' );
} );

test( 'after save the panel shows the status and date the server saved', () => {
	const { document } = new JSDOM(
		`<span class="course-status draft">Draft</span>
		<select id="cb-course-publish-status" data-publish-label="Published" data-future-label="Scheduled" data-primary-status="publish">
			<option value="publish" selected>Published</option><option value="draft">Draft</option><option value="pending">Pending Review</option>
		</select>
		<select id="cb-course-publish-visibility"><option value="public">Public</option><option value="private">Private</option></select>
		<label id="cb-course-publish-date-label" data-scheduled-label="Scheduled for" data-published-label="Published on"></label>
		<input type="datetime-local" id="cb-course-publish-date" value="2026-12-23T16:40" data-utc-offset="25200">`
	).window;
	const context = { document, Date: FakeDate };
	vm.createContext( context );
	vm.runInContext( `${ source }; globalThis.save = ( data ) => BuilderEditCourse.prototype.syncSavedStatus( data );`, context );
	const state = () => [
		document.querySelector( '.course-status' ).className,
		document.querySelector( '.course-status' ).textContent,
		document.querySelector( '#cb-course-publish-status' ).selectedOptions[ 0 ].textContent,
		document.querySelector( '#cb-course-publish-visibility' ).value,
		document.querySelector( 'label' ).textContent,
		document.querySelector( 'input' ).value,
	];

	context.save( { status: 'future', status_label: 'Scheduled', post_date: '2026-12-23T16:40' } );
	assert.deepEqual( state(), [ 'course-status future', 'Scheduled', 'Scheduled', 'public', 'Scheduled for', '2026-12-23T16:40' ] );

	context.save( { status: 'publish', status_label: 'Published', post_date: '2026-12-23T16:30' } );
	assert.deepEqual( state(), [ 'course-status publish', 'Published', 'Published', 'public', 'Published on', '2026-12-23T16:30' ] );

	context.save( { status: 'private', status_label: 'Private', post_date: '2026-12-23T16:30' } );
	assert.deepEqual( state(), [ 'course-status private', 'Private', 'Published', 'private', 'Published on', '2026-12-23T16:30' ] );
} );
