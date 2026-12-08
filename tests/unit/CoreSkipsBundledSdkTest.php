<?php
/**
 * When WordPress provides php-ai-client, embeddings must not enter the
 * bundled SDK paths, which depend on the pre-release fork's APIs.
 *
 * @package WPVDB
 */

namespace WPVDB\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPVDB\Core;

class CoreSkipsBundledSdkTest extends TestCase {

	/**
	 * Entering the transporter branch loads the discovery class, because the
	 * harness's loader serves the bundled copy.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_embedding_goes_straight_to_http_when_core_has_the_client() {
		require_once dirname( __DIR__ ) . '/fixtures/http-stubs.php';
		define( 'WPVDB_BUNDLED_AI_CLIENT', false );
		$GLOBALS['wpvdb_test_http_requests'] = array();

		$embedding = Core::get_embedding( 'example text', 'text-embedding-3-small', 'https://api.openai.com/v1/', 'sk-test' );

		$this->assertSame( array( 0.1, 0.2 ), $embedding );
		$this->assertCount( 1, $GLOBALS['wpvdb_test_http_requests'] );
		$this->assertFalse( class_exists( 'Http\\Discovery\\Psr18ClientDiscovery', false ), 'The bundled transporter path ran.' );
	}

	/**
	 * The SDK's own embeddings request can't carry the no-redirect option, so
	 * the default OpenAI endpoint goes through the same HTTP paths as any other.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_default_openai_endpoint_does_not_use_the_sdk_embeddings_call() {
		require_once dirname( __DIR__ ) . '/fixtures/http-stubs.php';
		$GLOBALS['wpvdb_test_http_requests'] = array();

		$embedding = Core::get_embedding( 'example text', 'text-embedding-3-small', 'https://api.openai.com/v1/', 'sk-test' );

		$this->assertSame( array( 0.1, 0.2 ), $embedding );
		$this->assertSame( 0, $GLOBALS['wpvdb_test_http_requests'][0]['args']['redirection'] );
		$this->assertFalse( class_exists( 'WordPress\\AiClient\\AiClient', false ), 'The SDK embeddings call ran.' );
	}
}
