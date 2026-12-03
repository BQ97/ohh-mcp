<?php

namespace Tests\Feature;

use App\Mcp\DatabaseServer;
use App\Mcp\Tools\DbSchemaProjects;
use App\Mcp\Tools\DbSchemaTableDetail;
use App\Mcp\Tools\DbSchemaTables;
use App\Mcp\Tools\DbSelectQuery;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Server\Contracts\Transport;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class McpDatabaseServerTest extends TestCase
{
    public function test_database_tools_are_registered_with_snake_case_names(): void
    {
        DatabaseServer::tools()->assertRegistered([
            DbSchemaProjects::class,
            DbSchemaTables::class,
            DbSchemaTableDetail::class,
            DbSelectQuery::class,
        ]);

        $this->assertSame('db_schema_projects', (new DbSchemaProjects)->name());
        $this->assertSame('db_schema_tables', (new DbSchemaTables)->name());
        $this->assertSame('db_schema_table_detail', (new DbSchemaTableDetail)->name());
        $this->assertSame('db_select_query', (new DbSelectQuery)->name());
    }

    public function test_select_query_tool_exposes_filter_and_ordering_parameters(): void
    {
        $schema = (new DbSelectQuery)->toArray()['inputSchema'];

        $this->assertArrayHasKey('where', $schema['properties']);
        $this->assertArrayHasKey('order_by', $schema['properties']);
        $this->assertSame(['*'], $schema['properties']['select']['default']);
    }

    public function test_schema_projects_tool_has_no_required_parameters(): void
    {
        $schema = (new DbSchemaProjects)->toArray()['inputSchema'];

        $this->assertArrayHasKey('keyword', $schema['properties']);
        $this->assertArrayHasKey('check_connection', $schema['properties']);
        $this->assertFalse($schema['properties']['check_connection']['default']);
        $this->assertArrayNotHasKey('required', $schema);
    }

    public function test_schema_projects_lists_connections_without_credentials(): void
    {
        config(['mcp_projects.described_project' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'description' => 'Demo project',
            'username' => 'mcp_reader',
            'password' => 'super-secret',
        ]]);

        DatabaseServer::tool(DbSchemaProjects::class, ['keyword' => 'described'])
            ->assertSee('described_project')
            ->assertSee('Demo project')
            ->assertSee('"driver":"sqlite"')
            ->assertDontSee('super-secret')
            ->assertDontSee('mcp_reader');
    }

    public function test_schema_projects_filters_by_keyword(): void
    {
        config(['mcp_projects.described_project' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'description' => 'Demo project',
        ]]);

        DatabaseServer::tool(DbSchemaProjects::class, ['keyword' => 'no-such-project'])
            ->assertSee('"count":0');
    }

    public function test_schema_projects_can_report_connection_status(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'mcp-probe-');

        config(['mcp_projects.described_project' => [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);

        try {
            DatabaseServer::tool(DbSchemaProjects::class, [
                'keyword' => 'described',
                'check_connection' => true,
            ])
                ->assertSee('"status":"ok"');
        } finally {
            DB::purge('mcp_runtime');
            @unlink($database);
        }
    }

    public function test_unknown_project_returns_json_error(): void
    {
        DatabaseServer::tool(DbSchemaTables::class, ['project' => 'missing_project'])
            ->assertSee('Project Not Found');
    }

    public function test_select_query_defaults_to_all_columns_and_applies_filters(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'mcp-test-');

        config(['database.connections.mcp_testing_setup' => $this->sqliteProjectConfig($database)]);
        config(['mcp_projects.mcp_testing' => $this->sqliteProjectConfig($database)]);

        Schema::connection('mcp_testing_setup')->create('widgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
        });

        DB::connection('mcp_testing_setup')->table('widgets')->insert([
            ['name' => 'alpha', 'status' => 'active'],
            ['name' => 'beta', 'status' => 'archived'],
        ]);

        try {
            DatabaseServer::tool(DbSelectQuery::class, [
                'project' => 'mcp_testing',
                'table' => 'widgets',
                'where' => [['status', 'archived']],
                'order_by' => [['name', 'desc']],
            ])
                ->assertSee('"name":"beta"')
                ->assertSee('"count":1');
        } finally {
            DB::purge('mcp_testing_setup');
            @unlink($database);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function sqliteProjectConfig(string $database): array
    {
        return [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ];
    }

    public function test_bom_prefixed_payload_is_accepted(): void
    {
        $transport = new CapturingTransport;

        (new DatabaseServer($transport))->handle("\u{FEFF}".'{"jsonrpc":"2.0","id":7,"method":"ping","params":{}}');

        $this->assertStringContainsString('"id":7', $transport->messages[0]);
        $this->assertStringNotContainsString('Parse error', $transport->messages[0]);
    }

    public function test_gzip_encoded_payload_is_accepted(): void
    {
        $transport = new CapturingTransport;

        (new DatabaseServer($transport))->handle(gzencode('{"jsonrpc":"2.0","id":8,"method":"ping","params":{}}'));

        $this->assertStringContainsString('"id":8', $transport->messages[0]);
        $this->assertStringNotContainsString('Parse error', $transport->messages[0]);
    }

    public function test_empty_body_returns_actionable_parse_error(): void
    {
        $transport = new CapturingTransport;

        (new DatabaseServer($transport))->handle('');

        $this->assertStringContainsString('-32700', $transport->messages[0]);
        $this->assertStringContainsString('JSON-RPC 2.0', $transport->messages[0]);
        $this->assertStringContainsString('hint', $transport->messages[0]);
    }

    public function test_form_urlencoded_http_payload_is_accepted(): void
    {
        $this->post('/mcp/database', [
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'tools/list',
        ])
            ->assertOk()
            ->assertSee('db_schema_tables');
    }
}

class CapturingTransport implements Transport
{
    /**
     * @var array<int, string>
     */
    public array $messages = [];

    public function onReceive(Closure $handler): void
    {
        //
    }

    public function send(string $message): void
    {
        $this->messages[] = $message;
    }

    public function run(): HttpResponse|StreamedResponse
    {
        throw new \LogicException('Not supported.');
    }

    public function stream(Closure $stream): void
    {
        //
    }
}
