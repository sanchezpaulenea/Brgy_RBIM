<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\TestCase;

class ApiExceptionMessageTest extends TestCase
{
    public function test_api_errors_return_the_exception_message_instead_of_server_error(): void
    {
        config(['app.debug' => false]);

        $response = app(ExceptionHandler::class)->render(
            Request::create('/api/v1/households/1', 'GET'),
            new RuntimeException('The household record could not be opened because the pet species link is missing.'),
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            'The household record could not be opened because the pet species link is missing.',
            $response->getData(true)['message'],
        );
    }

    public function test_an_oversized_pwd_id_is_reported_as_the_pwd_rule(): void
    {
        config(['app.debug' => false]);

        $response = app(ExceptionHandler::class)->render(
            Request::create('/api/v1/residents/1/health', 'POST'),
            new RuntimeException(
                "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'pwd_id_number' at row 1 (Connection: mysql, SQL: insert into `health` (`pwd_id_number`) values (1234567890123456))",
            ),
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            'PWD ID number must be exactly 16 digits.',
            $response->getData(true)['message'],
        );
    }
}
