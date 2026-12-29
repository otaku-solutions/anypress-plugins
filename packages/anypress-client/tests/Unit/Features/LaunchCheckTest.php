<?php

namespace Tests\Unit\Features;

use AnyPressClient\Features\LaunchCheck;
use Brain\Monkey\Functions;
use Tests\Unit\TestCase;

class LaunchCheckTest extends TestCase
{
    public function test_finds_forms_in_shortcodes_and_blocks(): void
    {
        $content = '[fluentform id="3"] <!-- wp:fluentfom/guten-block {"formId":"7","themeStyle":""} /--> [fluentform type="conversational" id=9] [fluentform id="3"]';
        $this->assertSame([3, 9, 7], LaunchCheck::form_ids_in($content));
        $this->assertSame([], LaunchCheck::form_ids_in('<!-- wp:paragraph --><p>fluentform</p>'));
    }

    public function test_fills_required_fields_email_and_name_parts(): void
    {
        Functions\when('wp_generate_password')->justReturn('abcdefgh');
        $inputs = [
            'names[first_name]' => ['element' => 'input_text'],
            'names[last_name]' => ['element' => 'input_text'],
            'email' => ['element' => 'input_email', 'rules' => ['required' => ['value' => true]]],
            'message' => ['element' => 'textarea', 'rules' => ['required' => ['value' => true]]],
            'note' => ['element' => 'textarea'],
            'topic' => ['element' => 'select', 'options' => ['' => 'Pick one', 'sales' => 'Sales', 'help' => 'Help'], 'rules' => ['required' => ['value' => true]]],
            'interests' => ['element' => 'input_checkbox', 'options' => ['a' => 'A'], 'rules' => ['required' => ['value' => true]]],
            'guests' => ['element' => 'input_number', 'rules' => ['required' => ['value' => true], 'min' => ['value' => '2']]],
            'when' => ['element' => 'input_date', 'raw' => ['settings' => ['date_format' => 'Y']], 'rules' => ['required' => ['value' => true]]],
            'address_1[city]' => ['element' => 'input_text', 'rules' => ['required' => ['value' => true]]],
            'address_1[zip]' => ['element' => 'input_text', 'rules' => ['required' => ['value' => true]]],
            'address_1[country]' => ['element' => 'select_country', 'rules' => ['required' => ['value' => true]]],
            'terms' => ['element' => 'terms_and_condition', 'rules' => ['required' => ['value' => true]]],
            'photo' => ['element' => 'input_file'],
        ];
        $data = LaunchCheck::fill($inputs, 'test@launch-check.invalid');
        $this->assertSame([
            'names' => ['first_name' => 'Launch check', 'last_name' => 'Launch check'],
            'email' => 'test@launch-check.invalid',
            'message' => 'Launch check',
            'topic' => 'sales',
            'interests' => ['a'],
            'guests' => '2',
            'when' => gmdate('Y'),
            'address_1' => ['city' => 'Launch check', 'zip' => '10001', 'country' => 'US'],
            'terms' => 'on',
        ], $data);
    }

    public function test_names_what_a_form_needs_when_it_cannot_be_filled_in(): void
    {
        $this->assertSame('a file upload', LaunchCheck::fill(['cv' => ['element' => 'input_file', 'rules' => ['required' => ['value' => true]]]], 'x@y.invalid'));
        $this->assertSame('a signature', LaunchCheck::fill(['sign' => ['element' => 'signature', 'rules' => ['required' => ['value' => true]]]], 'x@y.invalid'));
    }
}
