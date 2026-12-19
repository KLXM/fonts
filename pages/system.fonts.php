<?php

/**
 * System › Fonts (admins): installed fonts with license, size and users; install fonts of the Google Fonts catalog,
 * upload own fonts (checked for the web), install the needed ones, remove single or all unused fonts. The console commands fonts:* do the same.
 */

use Klxm\Fonts\CustomFonts;
use Klxm\Fonts\Fonts;
use Klxm\Fonts\Usages;
use Redaxo\Core\Core;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\Translation\Translatable;
use Redaxo\Core\View\Component\Badge;
use Redaxo\Core\View\Component\BadgeVariant;
use Redaxo\Core\View\Component\Button;
use Redaxo\Core\View\Component\ButtonSize;
use Redaxo\Core\View\Component\ButtonVariant;
use Redaxo\Core\View\Component\IconName;
use Redaxo\Core\View\Component\Section;
use Redaxo\Core\View\Component\Table;
use Redaxo\Core\View\Component\TableColumn;
use Redaxo\Core\View\Component\TableColumnType;
use Redaxo\Core\View\Html;
use Redaxo\Core\View\Message;

use function Redaxo\Core\View\escape;

$csrf = CsrfToken::factory('fonts');
$func = Request::post('func', 'string', '');
$id = Request::post('font', 'string', '');
$term = trim(Request::post('q', 'string', ''));
$category = Request::post('category', 'string', '');
$onlyVariable = Request::post('variable', 'bool', false);
$onlyItalic = Request::post('italic_only', 'bool', false);
$sample = mb_substr(trim(Request::post('sample', 'string', '')), 0, 120);
if (!in_array($category, Fonts::CATEGORIES, true)) {
    $category = '';
}

/** POST form with token, action and optional font; $inner is HTML */
$form = static function (string $func, string $inner, string $font = '') use ($csrf): string {
    return '<form method="post" action="' . escape(Url::currentBackendPage()) . '">' . $csrf->getHiddenField()
        . '<input type="hidden" name="func" value="' . escape($func) . '">'
        . ('' !== $font ? '<input type="hidden" name="font" value="' . escape($font) . '">' : '') . $inner . '</form>';
};

/** Sample of a font in its own typeface (assets/preview.js, file from the own server) */
$preview = static fn (string $id, string $family): string => '<span class="fonts-preview" data-font-preview="' . escape(Fonts::previewUrl($id)) . '" data-font-id="' . escape($id) . '">'
    . escape($family) . '</span>';

if ('' !== $func && !$csrf->isValid()) {
    echo Message::error(I18n::msg('csrf_token_invalid'));
    $func = '';
}
$result = static fn (array $r): string => $r['ok'] ? Message::success(escape($r['message'])) : Message::error(escape($r['message']));
switch ($func) {
    case 'install':
        session_write_close();
        $hit = Fonts::catalog()[$id] ?? null;
        echo $result(Fonts::install($id, [
            'variable' => null !== $hit && $hit['variable'],
            'styles' => Request::post('italic', 'bool', false) ? ['normal', 'italic'] : ['normal'],
        ], (string) Core::getUser()?->login));
        break;

    case 'upload':
        if (!Request::post('rights', 'bool', false)) {
            echo Message::error(I18n::msg('fonts_custom_rights_missing'));
            break;
        }
        // $_FILES['files'] of a multiple input: [name => [...], tmp_name => [...], error => [...]]
        $up = $_FILES['files'] ?? null;
        $files = [];
        if (is_array($up) && is_array($up['name'] ?? null)) {
            foreach ($up['name'] as $i => $name) {
                $tmp = (string) ($up['tmp_name'][$i] ?? '');
                if (UPLOAD_ERR_OK === (int) ($up['error'][$i] ?? UPLOAD_ERR_NO_FILE) && is_uploaded_file($tmp)) {
                    $files[(string) $name] = $tmp;
                }
            }
        }
        $r = CustomFonts::add($files, Request::post('family', 'string', ''), Request::post('category', 'string', ''),
            mb_substr(Request::post('license', 'string', ''), 0, 20000), (string) Core::getUser()?->login);
        echo $result($r);
        if ([] !== $r['warnings']) {
            echo Message::warning('<strong>' . I18n::msg('fonts_custom_warnings') . ':</strong><ul><li>' . implode('</li><li>', array_map(escape(...), $r['warnings'])) . '</li></ul>');
        }
        $category = '';
        break;

    case 'remove':
        echo $result(Fonts::remove($id, Request::post('force', 'bool', false)));
        break;

    case 'clean':
        $removed = Fonts::clean();
        echo Message::success(I18n::msg('fonts_cleaned', [] !== $removed ? implode(', ', $removed) : '–'));
        break;

    case 'sync':
        session_write_close();
        $failed = [];
        foreach (Fonts::sync(false, (string) Core::getUser()?->login) as $fid => $r) {
            if (!$r['ok']) {
                $failed[] = $fid . ': ' . $r['message'];
            }
        }
        echo [] === $failed ? Message::success(I18n::msg('fonts_synced')) : Message::error(escape(implode("\n", $failed)));
        break;
}

// ---------- installed fonts ----------
$installed = Fonts::installed();
$used = Fonts::used();
$missing = Fonts::missing();
$unused = Fonts::unused();
if ([] !== $missing) {
    echo Message::warning(I18n::msg('fonts_missing', implode(', ', $missing)));
}

$rows = [];
foreach ($installed as $fid => $f) {
    $rows[] = ['id' => $fid, 'font' => $f, 'users' => Usages::of($fid), 'used' => in_array($fid, $used, true), 'own' => CustomFonts::SOURCE === ($f['source'] ?? '')];
}
$table = new Table([
    new TableColumn(new Translatable('fonts_font'), static fn (array $r): Html => Html::raw(
        '<strong>' . escape((string) $r['font']['family']) . '</strong> <code>' . escape($r['id']) . '</code>'
        . ($r['own'] ? ' ' . new Badge(I18n::rawMsg('fonts_custom_badge'), BadgeVariant::Info)->render() : '')
        . $preview($r['id'], (string) $r['font']['family'])
        . ('' !== ($r['font']['copyright'] ?? '') ? '<br><small>' . escape((string) $r['font']['copyright']) . '</small>' : ''),
    )),
    new TableColumn(new Translatable('fonts_styles'), static fn (array $r): string => Fonts::describe($r['font'])),
    new TableColumn(new Translatable('fonts_license'), static fn (array $r): Html => Html::raw(
        escape((string) ($r['font']['license_name'] ?? $r['font']['license'])) . '<br><small><a href="' . escape(Fonts::url($r['id'] . '/LICENSE.txt')) . '">LICENSE.txt</a></small>',
    )),
    new TableColumn(new Translatable('fonts_size'), static fn (array $r): Html => Html::raw(
        escape(Fonts::size(Fonts::pageBytes($r['font']))) . '<br><small>' . I18n::msg('fonts_size_total', Fonts::size((int) $r['font']['bytes'])) . '</small>',
    ), TableColumnType::Number),
    new TableColumn(new Translatable('fonts_used_by'), static fn (array $r): Html => Html::raw($r['used']
        ? escape(implode(', ', $r['users']))
        : (string) new Badge(I18n::rawMsg('fonts_unused'), BadgeVariant::Warning)->render())),
    new TableColumn(new Translatable('fonts_actions'), static fn (array $r): Html => Html::raw($form('remove',
        ($r['used'] ? '<input type="hidden" name="force" value="1">' : '')
        . (string) new Button(new Translatable('fonts_remove'), icon: IconName::Delete, variant: ButtonVariant::Danger, size: ButtonSize::Small,
            confirm: I18n::rawMsg($r['used'] ? 'fonts_remove_used_confirm' : 'fonts_remove_confirm', (string) $r['font']['family']), type: 'submit')->render(),
        $r['id'])), TableColumnType::Action),
], $rows, empty: new Translatable('fonts_none'));

$buttons = '<div class="rex-button-toolbar">'
    . $form('sync', (string) new Button(new Translatable('fonts_sync'), icon: IconName::Refresh, type: 'submit')->render())
    . ([] !== $unused ? ' ' . $form('clean', (string) new Button(I18n::rawMsg('fonts_clean', (string) count($unused)), icon: IconName::Delete, variant: ButtonVariant::Danger,
        confirm: I18n::rawMsg('fonts_clean_confirm', implode(', ', $unused)), type: 'submit')->render()) : '')
    . '</div>';

echo new Section(
    title: new Translatable('fonts_installed_title'),
    body: Html::raw('<p>' . I18n::msg('fonts_intro') . '</p>'),
    content: $table,
    footer: Html::raw($buttons),
)->render();

// ---------- own font ----------
$catOptions = '';
foreach (Fonts::CATEGORIES as $c) {
    $catOptions .= '<option value="' . escape($c) . '">' . I18n::msg('fonts_category_' . str_replace('-', '_', $c)) . '</option>';
}
$field = static fn (string $for, string $label, string $control, string $note = ''): string => '<div class="rex-field"><div class="rex-field-label">'
    . ('' !== $for ? '<label for="' . $for . '">' . $label . '</label>' : $label) . '</div><div class="rex-field-control">' . $control
    . ('' !== $note ? '<p class="rex-field-note">' . $note . '</p>' : '') . '</div></div>';
$upload = '<form method="post" enctype="multipart/form-data" action="' . escape(Url::currentBackendPage()) . '">' . $csrf->getHiddenField()
    . '<input type="hidden" name="func" value="upload">'
    . $field('fonts-files', I18n::msg('fonts_custom_files'), '<input class="rex-input" type="file" id="fonts-files" name="files[]" multiple required accept=".woff2,.woff,.ttf,.otf,.zip,.css,.txt">')
    . $field('fonts-family', I18n::msg('fonts_custom_family'), '<input class="rex-input" type="text" id="fonts-family" name="family" maxlength="80" autocomplete="off">', I18n::msg('fonts_custom_family_note'))
    . $field('fonts-custom-category', I18n::msg('fonts_category'), '<select class="rex-input" id="fonts-custom-category" name="category">' . $catOptions . '</select>')
    . $field('fonts-license', I18n::msg('fonts_custom_license'), '<textarea class="rex-input" id="fonts-license" name="license" rows="3"></textarea>', I18n::msg('fonts_custom_license_note'))
    . $field('', '', '<label><input type="checkbox" name="rights" value="1" required> ' . I18n::msg('fonts_custom_rights') . '</label>')
    . (string) new Button(new Translatable('fonts_custom_upload'), icon: IconName::Add, type: 'submit')->render()
    . '</form>';
echo new Section(
    title: new Translatable('fonts_custom_title'),
    body: Html::raw('<p>' . I18n::msg('fonts_custom_intro') . '</p>' . $upload),
    collapsible: true,
    collapsed: 'upload' !== $func,
)->render();

// ---------- add a font ----------
$options = '<option value="">' . I18n::msg('fonts_category_all') . '</option>';
foreach (Fonts::CATEGORIES as $c) {
    $options .= '<option value="' . escape($c) . '"' . ($c === $category ? ' selected' : '') . '>' . I18n::msg('fonts_category_' . str_replace('-', '_', $c)) . '</option>';
}
$search = $form('search',
    '<div class="rex-field"><div class="rex-field-label"><label for="fonts-q">' . I18n::msg('fonts_search_label') . '</label></div>'
    . '<div class="rex-field-control"><input class="rex-input" type="search" id="fonts-q" name="q" value="' . escape($term) . '" spellcheck="false" autocomplete="off"></div></div>'
    . '<div class="rex-field"><div class="rex-field-label"><label for="fonts-category">' . I18n::msg('fonts_category') . '</label></div>'
    . '<div class="rex-field-control"><select class="rex-input" id="fonts-category" name="category">' . $options . '</select>'
    . '</div></div>'
    . '<div class="rex-field"><div class="rex-field-label">' . I18n::msg('fonts_filter') . '</div><div class="rex-field-control">'
    . '<label><input type="checkbox" name="variable" value="1"' . ($onlyVariable ? ' checked' : '') . '> ' . I18n::msg('fonts_filter_variable') . '</label> &nbsp; '
    . '<label><input type="checkbox" name="italic_only" value="1"' . ($onlyItalic ? ' checked' : '') . '> ' . I18n::msg('fonts_filter_italic') . '</label>'
    . '<p class="rex-field-note">' . I18n::msg('fonts_search_note') . '</p></div></div>'
    . '<div class="rex-field"><div class="rex-field-label"><label for="fonts-sample">' . I18n::msg('fonts_sample') . '</label></div>'
    . '<div class="rex-field-control"><input class="rex-input" type="text" id="fonts-sample" name="sample" value="' . escape($sample) . '" placeholder="' . I18n::msg('fonts_sample_default') . '" data-font-sample></div></div>'
    . (string) new Button(new Translatable('fonts_search'), icon: IconName::Search, type: 'submit')->render());

$hits = Fonts::search($term, $category, 40, ['variable' => $onlyVariable, 'italic' => $onlyItalic]);
$catalogError = [] === $hits && [] === Fonts::catalog();
$results = new Table([
    new TableColumn(new Translatable('fonts_font'), static fn (array $f): Html => Html::raw('<strong>' . escape($f['family']) . '</strong> <code>' . escape($f['id']) . '</code>' . $preview($f['id'], $f['family']))),
    new TableColumn(new Translatable('fonts_category'), static fn (array $f): string => I18n::rawMsg('fonts_category_' . str_replace('-', '_', $f['category']))),
    new TableColumn(new Translatable('fonts_styles'), static fn (array $f): string => ($f['variable'] ? I18n::rawMsg('fonts_variable_short') . ' · ' : '')
        . implode(', ', $f['weights']) . (in_array('italic', $f['styles'], true) ? ' + ' . I18n::rawMsg('fonts_italic') : '')),
    new TableColumn(new Translatable('fonts_license'), static fn (array $f): string => $f['license']),
    new TableColumn(new Translatable('fonts_actions'), static fn (array $f): Html => Html::raw(null !== Fonts::get($f['id'])
        ? (string) new Badge(I18n::rawMsg('fonts_is_installed'), BadgeVariant::Success)->render()
        : $form('install',
            '<input type="hidden" name="q" value="' . escape($term) . '"><input type="hidden" name="category" value="' . escape($category) . '">'
            . ($onlyVariable ? '<input type="hidden" name="variable" value="1">' : '') . ($onlyItalic ? '<input type="hidden" name="italic_only" value="1">' : '')
            . (in_array('italic', $f['styles'], true) ? '<label><input type="checkbox" name="italic" value="1"> ' . I18n::msg('fonts_with_italic') . '</label> ' : '')
            . (string) new Button(new Translatable('fonts_install'), icon: IconName::Add, size: ButtonSize::Small, type: 'submit')->render(),
            $f['id'])), TableColumnType::Action),
], $hits, empty: new Translatable('fonts_no_hits'));

echo new Section(
    title: new Translatable('fonts_add_title'),
    body: Html::raw(($catalogError ? Message::error(I18n::msg('fonts_catalog_error')) : '') . '<p>' . I18n::msg('fonts_add_intro') . '</p>' . $search),
    content: $results,
)->render();

// ---------- users ----------
$list = '';
foreach (Usages::all() as $name => $usage) {
    $items = [];
    try {
        foreach ($usage->fonts() as $fid => $req) {
            $items[] = '<code>' . escape((string) $fid) . '</code>' . (true === $req ? ' <small>(' . I18n::msg('fonts_keep') . ')</small>' : '');
        }
    } catch (Throwable $e) {
        $items[] = escape($e->getMessage());
    }
    $list .= '<li><strong>' . escape(Usages::label($name)) . '</strong>: ' . ([] !== $items ? implode(', ', $items) : '–') . '</li>';
}
echo new Section(
    title: new Translatable('fonts_users_title'),
    body: Html::raw('<p>' . I18n::msg('fonts_users_intro') . '</p>' . ('' !== $list ? '<ul>' . $list . '</ul>' : '<p>' . I18n::msg('fonts_no_users') . '</p>')),
    collapsible: true,
    collapsed: true,
)->render();
