/*!
 * パスワード保護フォームの送信を REST で行い、エラーをフォーム上に表示する
 *
 * フォームは JS がなくても動く（エンドポイントがリダイレクトで応える）。
 * この JS は、パスワードが違うときに遷移せずにエラーを出すための上乗せ。
 *
 * @handle pubpla-gatekeeper-post-password
 * @deps jquery, wp-api-fetch, wp-i18n
 */

jQuery( document ).ready( function( $ ) {
	'use strict';

	// サーバー側で送信先を書き換えたフォームだけ。コアのままのフォームは通常どおり送信させる。
	$( 'form[data-pubpla-gatekeeper="post-password"]' ).on( 'submit', function( e ) {
		e.preventDefault();

		const $form = $( this );
		const $submitButton = $form.find( 'input[type="submit"]' );
		const $passwordInput = $form.find( 'input[name="post_password"]' );

		$submitButton.prop( 'disabled', true );
		$form.find( '.password-error' ).remove();

		wp.apiFetch( {
			url: $form.attr( 'action' ),
			method: 'POST',
			data: {
				post_password: $passwordInput.val(),
			},
		} ).then( function( response ) {
			window.location.href = response.url;
		} ).catch( function( error ) {
			$submitButton.prop( 'disabled', false );
			// サーバーのメッセージは HTML として解釈させない。
			$( '<div class="password-error" role="alert"></div>' )
				.css( { color: 'red', marginTop: '10px' } )
				.text( error.message || wp.i18n.__( 'The password could not be checked. Please try again.', 'pubpla-gatekeeper' ) )
				.appendTo( $form );
		} );
	} );
} );
