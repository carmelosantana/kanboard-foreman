<?php

namespace Kanboard\Plugin\Foreman\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Plugin\Foreman\Controller\JobsController;
use Kanboard\Plugin\Foreman\Plugin;
use KanboardTests\units\Base;
use function Kanboard\Plugin\Foreman\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class SettingsContractTest extends Base
{
    use ReleasesConnection;

    public function testJobsRendersTheSettingsContract(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        version_1($this->container['db']->getConnection());
        $this->container['request'] = new Request($this->container, [
            'PHP_SELF' => '/index.php',
            'REQUEST_URI' => '/index.php',
            'REQUEST_METHOD' => 'GET',
        ], ['controller' => 'JobsController', 'action' => 'index', 'plugin' => 'Foreman']);
        $this->container['router']->dispatch();
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $this->container['hook'] = new Hook();
        $this->container['hook']->on('foreman:host', ['visit_fallback' => 'never']);
        (new Plugin($this->container))->initialize();
        $this->container['configModel']->save(['foreman_core_cronjob' => '1']);
        $this->container['foremanSettings']->markCliSeen();

        $response = $this->getMockBuilder(Response::class)
            ->setConstructorArgs([$this->container])
            ->onlyMethods(['html'])
            ->getMock();
        $html = '';
        $response->expects($this->once())->method('html')->willReturnCallback(static function (string $body) use (&$html): void {
            $html = $body;
        });
        $this->container['response'] = $response;
        (new JobsController($this->container))->index();

        $this->assertSettingsContract($html, 'split', '#config-section .sidebar-content');

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector('#config-section .sidebar-content');
        $this->assertSame('Jobs', trim($content->querySelector('.page-header h2')->textContent));
        $intro = $content->querySelector('[data-slot="settings-intro"]');
        $this->assertStringContainsString('Cron last seen', $intro->textContent);
        $this->assertStringContainsString('php cli foreman:run', $intro->querySelector('code')->textContent);

        $form = $content->querySelector('form[data-settings-form]');
        $scheduling = $form->querySelector('[data-slot="settings-section"]');
        $this->assertSame('Scheduling', trim($scheduling->querySelector('h3')->textContent));
        foreach (['foreman_visit_mode' => 'never', 'foreman_core_cronjob' => '1'] as $name => $value) {
            $field = $scheduling->querySelector('select[name="'.$name.'"]');
            $row = $field->closest('[data-slot="setting"]');
            $this->assertSame('sm', $row->getAttribute('data-width'));
            $this->assertSame($field->id, $row->querySelector('label')->getAttribute('for'));
            $this->assertSame($row->querySelector('[data-part="desc"]')->id, $field->getAttribute('aria-describedby'));
            $this->assertNotNull($field->querySelector('option[selected][value="'.$value.'"]'));
        }
        $this->assertSame('Managed by the host', trim($scheduling->querySelector('[data-part="source"]')->textContent));
        $this->assertSame('All changes saved', trim($form->querySelector('[data-slot="save-bar"] [data-part="state"]')->textContent));
        $this->assertSame('Discard', trim($form->querySelector('[data-slot="save-bar"] button[type="button"][data-action="discard"]')->textContent));

        $jobs = $content->querySelector('[data-slot="settings-section"][data-own-actions]');
        $this->assertSame('Jobs', trim($jobs->querySelector('h3')->textContent));
        $this->assertSame($form->parentNode, $jobs->parentNode);
        $rows = $jobs->querySelectorAll('table tbody tr');
        $this->assertGreaterThan(0, $rows->length);
        foreach ($rows as $row) {
            $actions = $row->querySelectorAll('form[method="post"]');
            $this->assertCount(2, $actions);
            $this->assertSame('Run now', trim($actions->item(0)->querySelector('button[type="submit"]')->textContent));
            $this->assertContains(trim($actions->item(1)->querySelector('button[type="submit"]')->textContent), ['Enable', 'Disable']);
        }
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
