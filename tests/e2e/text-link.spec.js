/**
 * E2E spec: 本文のテキストリンク（書式「affilicard リンク」。#228）
 *
 * - 表示：商品の今の URL への差し替え・計測用の属性・出せない商品はリンクを外して文字だけ
 * - エディタ：段落を直しても affilicard リンクの属性が残る（書式として登録しているため）
 * - エディタ：文字を選んで「affilicard リンク」から商品を選ぶと、保存の形で付く
 */

'use strict';

const { test, expect } = require('@playwright/test');
const fs = require('fs');

const seed = JSON.parse(fs.readFileSync('artifacts/seed.json', 'utf8'));

async function openEditor(page, url) {
	await page.goto(url);
	await page.waitForFunction(
		() =>
			window.wp &&
			window.wp.data &&
			window.wp.data.select('core/editor') &&
			window.wp.data.dispatch('core/preferences')
	);
	await page.evaluate(() => {
		window.wp.data
			.dispatch('core/preferences')
			.set('core/edit-post', 'welcomeGuide', false);
	});
	return page.frameLocator('iframe[name="editor-canvas"]');
}

test('表示：在庫ありは商品の URL と計測用の属性、在庫切れ・下書き商品は文字だけ', async ({
	page,
}) => {
	await page.goto(`/?p=${seed.textLinkPostId}`);

	const link = page.locator('a.affilicard-link', { hasText: 'リンクA' });
	await expect(link).toHaveAttribute('href', 'https://example.com/aff-a');
	await expect(link).toHaveAttribute('data-affilicard-platform', 'dmm-books');
	await expect(link).toHaveAttribute(
		'data-affilicard-product-id',
		String(seed.availableProductId)
	);
	await expect(link).toHaveAttribute('rel', 'nofollow sponsored noopener');
	await expect(link).toHaveAttribute('target', '_blank');

	const content = page
		.locator('.entry-content, .wp-block-post-content')
		.first();
	await expect(content).toContainText('リンクB');
	await expect(content).toContainText('リンクC');
	await expect(page.locator('a', { hasText: 'リンクB' })).toHaveCount(0);
	await expect(page.locator('a', { hasText: 'リンクC' })).toHaveCount(0);
	// GTM のトリガー（a[data-affilicard-platform]）に乗るのは差し替えたリンクだけ
	await expect(content.locator('a[data-affilicard-platform]')).toHaveCount(1);
});

test('エディタ：段落を直しても affilicard リンクの属性が残る', async ({
	page,
}) => {
	const canvas = await openEditor(
		page,
		`/wp-admin/post.php?post=${seed.textLinkPostId}&action=edit`
	);
	const paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
	await paragraph.click();
	await page.keyboard.press('End');
	await page.keyboard.type(' 追記');

	const serialized = await page.evaluate(() =>
		window.wp.data.select('core/editor').getEditedPostContent()
	);
	expect(serialized).toContain('追記');
	// 属性の並びはエディタの書き出し方に任せ、中身だけを確かめる
	const links = serialized.match(/<a [^>]*>[^<]*<\/a>/g) || [];
	expect(links).toHaveLength(3);
	const linkA = links.find((l) => l.includes('>リンクA<'));
	expect(linkA).toContain('class="affilicard-link"');
	expect(linkA).toContain(
		`data-affilicard-product-id="${seed.availableProductId}"`
	);
	expect(linkA).toContain('href="https://example.com/fallback"');
	for (const link of links) {
		expect(link).toMatch(/data-affilicard-product-id="\d+"/);
	}
});

test('エディタ：文字を選んで「affilicard リンク」から商品を選ぶと付く', async ({
	page,
}) => {
	const canvas = await openEditor(page, '/wp-admin/post-new.php');
	await page.evaluate(() => {
		const { createBlock } = window.wp.blocks;
		window.wp.data
			.dispatch('core/block-editor')
			.insertBlocks(
				createBlock('core/paragraph', { content: '作品名を選ぶ' })
			);
	});

	const paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
	await paragraph.click();
	// 段落の文字をすべて選ぶ
	await page.keyboard.press('End');
	await page.keyboard.press('Shift+Home');

	// ツールバーの「▼」（その他の書式）→「affilicard リンク」
	await page
		.getByRole('toolbar', { name: 'Block tools' })
		.getByRole('button', { name: 'More' })
		.click();
	await page.getByRole('menuitem', { name: 'affilicard リンク' }).click();

	const combobox = page.getByRole('combobox', { name: 'リンクする商品' });
	await combobox.fill('E2E 在庫あり');
	await page
		.getByRole('option', {
			name: new RegExp(`#${seed.availableProductId}`),
		})
		.click();

	// 商品を取り直してから書式を付けるので、付くまで待つ
	let link;
	await expect
		.poll(async () => {
			const serialized = await page.evaluate(() =>
				window.wp.data.select('core/editor').getEditedPostContent()
			);
			link = (serialized.match(/<a [^>]*>作品名を選ぶ<\/a>/) || [])[0];
			return link;
		})
		.toBeDefined();
	expect(link).toContain('class="affilicard-link"');
	expect(link).toContain(
		`data-affilicard-product-id="${seed.availableProductId}"`
	);
	// 予備の URL（在庫あり商品のアフィリエイト URL）
	expect(link).toContain('href="https://example.com/aff-a"');
});

test('エディタ：普通のリンクが付いた文字に付けても <a> を入れ子にしない', async ({
	page,
}) => {
	const canvas = await openEditor(page, '/wp-admin/post-new.php');
	await page.evaluate(() => {
		const { createBlock } = window.wp.blocks;
		window.wp.data.dispatch('core/block-editor').insertBlocks(
			createBlock('core/paragraph', {
				content: '<a href="https://other.example/">既存リンク</a>',
			})
		);
	});

	const paragraph = canvas.locator('p[data-type="core/paragraph"]').first();
	await paragraph.click();
	await page.keyboard.press('End');
	await page.keyboard.press('Shift+Home');

	await page
		.getByRole('toolbar', { name: 'Block tools' })
		.getByRole('button', { name: 'More' })
		.click();
	await page.getByRole('menuitem', { name: 'affilicard リンク' }).click();
	const combobox = page.getByRole('combobox', { name: 'リンクする商品' });
	await combobox.fill('E2E 在庫あり');
	await page
		.getByRole('option', {
			name: new RegExp(`#${seed.availableProductId}`),
		})
		.click();

	let serialized = '';
	await expect
		.poll(async () => {
			serialized = await page.evaluate(() =>
				window.wp.data.select('core/editor').getEditedPostContent()
			);
			return serialized.includes('affilicard-link');
		})
		.toBe(true);
	expect(serialized.match(/<a /g)).toHaveLength(1);
	expect(serialized).not.toContain('other.example');
	expect(serialized).toContain(
		`data-affilicard-product-id="${seed.availableProductId}"`
	);
});
