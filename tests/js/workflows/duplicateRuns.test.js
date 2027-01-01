/**
 * PR のワークフローを**同じ PR で重ねて走らせない**ための配線を固定する。
 *
 * 2026-12 は、PR 本文の編集だけで同じコミットのプレビューを 67 回作り直し、続けて push した PR では
 * 追い越されたビルドの公開が 25 回失敗して赤くなった（公開は PR の最新の head と合わないビルドを拒む）。
 *
 * - 必須チェックの CI・E2E は、ワークフローごと paths-ignore で外さない（チェックが付かずマージできなくなる）
 * - main への push の実行は取り消さない（マージコミットの必須チェックの結果を後から確かめるため）
 */
import fs from 'fs';
import path from 'path';

const read = ( name ) =>
	fs.readFileSync( path.join( __dirname, '../../../.github/workflows', name ), 'utf8' );

describe( '同じ PR の古い実行の取り消し', () => {
	test.each( [
		[ 'ci.yml', 'ci' ],
		[ 'e2e.yml', 'e2e' ],
	] )( '%s は PR の古い実行だけを取り消し、main の実行は残す', ( file, prefix ) => {
		expect( read( file ) ).toContain(
			[
				'concurrency:',
				`  group: ${ prefix }-\${{ github.event.pull_request.number || github.run_id }}`,
				'  cancel-in-progress: true',
			].join( '\n' )
		);
		expect( read( file ) ).not.toMatch( /^\s+paths(-ignore)?:/m );
	} );

	test( 'pr-preview-build.yml は PR の古いビルドを取り消す', () => {
		expect( read( 'pr-preview-build.yml' ) ).toContain(
			[
				'concurrency:',
				'  group: pr-preview-build-${{ github.event.pull_request.number }}',
				'  cancel-in-progress: true',
			].join( '\n' )
		);
	} );
} );

describe( 'PR のプレビュー', () => {
	// edited を外すと、本文に置いたボタンは本文の上書きで消えたまま戻らない。2 つは必ず組にする。
	test( '本文の編集ではビルドせず、ボタンは本文ではなくコメントに置く', () => {
		expect( read( 'pr-preview-build.yml' ) ).toMatch(
			/^ {4}types: \[opened, synchronize, reopened\]$/m
		);
		expect( read( 'pr-preview-publish.yml' ) ).toMatch( /^ {6}mode: comment$/m );
	} );
} );
