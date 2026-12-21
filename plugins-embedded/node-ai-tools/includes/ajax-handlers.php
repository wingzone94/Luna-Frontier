<?php
/**
 * AJAX ハンドラ
 *
 * @package Node_AI_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'node_ai_dispatch_connect_event' ) ) {
    /**
     * Node Connect へAI処理結果を通知する（プラグイン未導入時は通常のWP actionとして無害）。
     */
    function node_ai_dispatch_connect_event( string $event, int $post_id, string $feature, string $error = '' ): void {
        $post = get_post( $post_id );
        do_action(
            'node_connect_event',
            $event,
            array(
                'post_id'   => $post_id,
                'title'     => $post instanceof WP_Post ? get_the_title( $post ) : '',
                'permalink' => $post instanceof WP_Post ? get_permalink( $post ) : '',
                'feature'   => sanitize_key( $feature ),
                'error'     => sanitize_text_field( $error ),
            )
        );
    }
}

if ( ! function_exists( 'node_ai_store_summary_result' ) ) {
    /**
     * Coreの要約結果を既存meta契約へ保存する（手動・自動生成共通）。
     *
     * @return array<string, mixed>|WP_Error
     */
    function node_ai_store_summary_result( int $post_id, $result, int $user_id = 0, ?string $source = null ) {
        $raw  = is_array( $result ) ? (string) ( $result['text'] ?? '' ) : (string) $result;
        $data = node_ai_parse_json_response( $raw );

        // 旧仕様と同じく、JSONでない応答も要約本文として保存できるようにする。
        if ( null === $data || ! isset( $data['summary'] ) ) {
            $data = array( 'summary' => $raw );
        }

        $summary = sanitize_textarea_field( (string) $data['summary'] );
        if ( '' === trim( $summary ) ) {
            return new WP_Error( 'summary_parse_failed', '要約結果の解析に失敗しました。' );
        }

        update_post_meta( $post_id, '_node_ai_summary', wp_slash( $summary ) );
        if ( null !== $source ) {
            update_post_meta( $post_id, '_node_ai_summary_source', Luna_Public_Text::signature( $source, $summary ) );
        }
        update_post_meta( $post_id, '_node_ai_summary_generated_at', current_time( 'mysql' ) );

        if ( function_exists( 'node_ai_core' ) ) {
            $provider = node_ai_core()->get_provider( $user_id, 'gemini' );
            if ( ! is_wp_error( $provider ) ) {
                update_post_meta( $post_id, '_node_ai_summary_provider', sanitize_text_field( $provider->get_label() ) );
                update_post_meta( $post_id, '_node_ai_summary_model', sanitize_text_field( $provider->get_model() ) );
            }
        }

        $attempts = (int) get_post_meta( $post_id, '_node_ai_summary_attempts', true );
        update_post_meta( $post_id, '_node_ai_summary_attempts', $attempts + 1 );
        update_post_meta( $post_id, '_node_ai_summary_last_attempt', current_time( 'mysql' ) );

        if ( isset( $data['tone_color'] ) ) {
            update_post_meta( $post_id, '_node_ai_tone_color', sanitize_hex_color( (string) $data['tone_color'] ) );
        }
        if ( isset( $data['vibe_keywords'] ) && is_array( $data['vibe_keywords'] ) ) {
            update_post_meta( $post_id, '_node_ai_keywords', array_map( 'sanitize_text_field', $data['vibe_keywords'] ) );
        }

        node_ai_dispatch_connect_event( 'ai_summary_completed', $post_id, 'summarize' );

        return array(
            'summary'    => $summary,
            'tone_color' => (string) ( $data['tone_color'] ?? '' ),
            'keywords'   => (array) ( $data['vibe_keywords'] ?? array() ),
        );
    }
}

if ( ! function_exists( 'node_ai_summary_lock_option_name' ) ) {
    /**
     * 投稿単位の要約生成ロック名。
     */
    function node_ai_summary_lock_option_name( int $post_id ): string {
        return 'node_ai_summary_lock_' . max( 0, $post_id );
    }
}

if ( ! function_exists( 'node_ai_acquire_summary_lock' ) ) {
    /**
     * 投稿単位の要約生成排他ロックを原子的に取得する（同時実行・二重生成防止）。
     */
    function node_ai_acquire_summary_lock( int $post_id, int $ttl = 90 ): bool {
        if ( $post_id <= 0 ) {
            return false;
        }

        global $wpdb;
        $lock_name = node_ai_summary_lock_option_name( $post_id );
        $now_unix  = time();
        $expires   = $now_unix + max( 1, $ttl );

        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                $lock_name,
                (string) $expires
            )
        );
        if ( false === $inserted ) {
            return false;
        }

        if ( 1 !== $inserted ) {
            $acquired = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
                    (string) $expires,
                    $lock_name,
                    $now_unix
                )
            );
            if ( 1 !== $acquired ) {
                return false;
            }
        }

        wp_cache_delete( $lock_name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        return true;
    }
}

if ( ! function_exists( 'node_ai_release_summary_lock' ) ) {
    /**
     * 投稿単位の要約生成排他ロックを解放する。
     */
    function node_ai_release_summary_lock( int $post_id ): void {
        if ( $post_id <= 0 ) {
            return;
        }

        $lock_name = node_ai_summary_lock_option_name( $post_id );
        delete_option( $lock_name );
        wp_cache_delete( $lock_name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }
}

if ( ! function_exists( 'node_ai_ajax_generate_summary' ) ) {
    /**
     * AI 要約生成 AJAX ハンドラ
     */
    function node_ai_ajax_generate_summary() {
        check_ajax_referer('node_ai_generate_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error(['message' => '権限がありません。']);
        }

        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (!$post_id) {
            wp_send_json_error(['message' => '不正な投稿IDです。']);
        }

        $post = get_post($post_id);
        if (!$post) {
            wp_send_json_error(['message' => '記事が見つかりません。']);
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array( 'message' => 'この記事を編集する権限がありません。' ) );
        }

        $content = Luna_Public_Text::from_raw( $post->post_content );
        if (empty(trim($content))) {
            wp_send_json_error(['message' => '記事本文が空です。']);
        }

        $custom_prompt = isset($_POST['custom_prompt']) && is_scalar($_POST['custom_prompt']) ? mb_substr(sanitize_text_field(wp_unslash((string) $_POST['custom_prompt'])), 0, 1000) : '';
        $max_lines     = isset($_POST['max_lines']) && is_scalar($_POST['max_lines']) ? max(1, min(10, intval($_POST['max_lines']))) : 3;
        $max_chars     = isset($_POST['max_chars']) && is_scalar($_POST['max_chars']) ? max(20, min(1000, intval($_POST['max_chars']))) : 120;

        // 保存（将来の再生成時のデフォルト用）
        update_post_meta($post_id, '_node_ai_custom_prompt', $custom_prompt);
        update_post_meta($post_id, '_node_ai_max_lines', $max_lines);
        update_post_meta($post_id, '_node_ai_max_chars', $max_chars);

        // もし使用モデルが指定されていれば、ユーザーのデフォルト設定として保存する
        if ( isset( $_POST['gemini_model'] ) && ! empty( $_POST['gemini_model'] ) ) {
            $gemini_model = sanitize_text_field( $_POST['gemini_model'] );
            if ( function_exists('node_is_valid_gemini_model_id') && node_is_valid_gemini_model_id( $gemini_model ) ) {
                update_user_meta( get_current_user_id(), 'node_gemini_model', $gemini_model );
            }
        }

        if ( ! function_exists( 'node_ai_core' ) ) {
            wp_send_json_error( array( 'message' => 'AI Core が読み込まれていません。' ) );
            return;
        }

        $core = node_ai_core();
        if ( ! $core->is_enabled() ) {
            wp_send_json_error( array( 'message' => 'AI機能が無効です。設定 → Luna AI から有効化してください。' ) );
            return;
        }

        if ( ! node_ai_acquire_summary_lock( $post_id ) ) {
            wp_send_json_error( array( 'message' => '現在この投稿の要約を生成中です。完了までお待ちください。' ) );
            return;
        }

        $payload = null;
        try {
            $result = $core->summarize(
                $content,
                array(
                    'custom_prompt' => $custom_prompt,
                    'max_lines'     => $max_lines,
                    'max_chars'     => $max_chars,
                ),
                get_current_user_id(),
                $post_id
            );

            if ( is_wp_error( $result ) ) {
                node_ai_dispatch_connect_event( 'ai_failed', $post_id, 'summarize', $result->get_error_message() );
                $payload = $result;
            } else {
                $payload = node_ai_store_summary_result( $post_id, $result, get_current_user_id(), $post->post_content );
                if ( is_wp_error( $payload ) ) {
                    node_ai_dispatch_connect_event( 'ai_failed', $post_id, 'summarize', $payload->get_error_message() );
                }
            }
        } finally {
            node_ai_release_summary_lock( $post_id );
        }

        if ( is_wp_error( $payload ) ) {
            wp_send_json_error( array( 'message' => $payload->get_error_message() ) );
            return;
        }

        wp_send_json_success( $payload );
    }
}

if ( ! function_exists( 'node_ai_parse_json_response' ) ) {
    /**
     * Gemini レスポンスから JSON を抽出する
     *
     * @param string $raw API 生レスポンス。
     * @return array<string, mixed>|null
     */
    function node_ai_parse_json_response( string $raw ): ?array {
        $clean = preg_replace( '/^```(?:json)?\s*/i', '', $raw );
        $clean = preg_replace( '/```\s*$/', '', (string) $clean );
        $clean = trim( (string) $clean );
        $data  = json_decode( $clean, true );

        if ( json_last_error() === JSON_ERROR_NONE && is_array( $data ) ) {
            return $data;
        }

        // text/plain 応答ではJSONの前後に説明文が付くことがあるため、最初の { から最後の } までを抽出して再試行
        $start = strpos( $clean, '{' );
        $end   = strrpos( $clean, '}' );
        if ( false !== $start && false !== $end && $end > $start ) {
            $data = json_decode( substr( $clean, $start, $end - $start + 1 ), true );
            if ( json_last_error() === JSON_ERROR_NONE && is_array( $data ) ) {
                return $data;
            }
        }

        return null;
    }
}

if ( ! function_exists( 'node_ai_ajax_fact_check' ) ) {
    /**
     * ファクトチェック AJAX ハンドラ
     */
    function node_ai_ajax_fact_check(): void {
        check_ajax_referer( 'node_ai_fact_check_action', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( array( 'message' => '権限がありません。' ) );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        if ( ! $post_id ) {
            wp_send_json_error( array( 'message' => '不正な投稿IDです。' ) );
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            wp_send_json_error( array( 'message' => '記事が見つかりません。' ) );
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array( 'message' => 'この記事を編集する権限がありません。' ) );
        }

        $content = Luna_Public_Text::from_raw( $post->post_content );
        if ( empty( trim( $content ) ) ) {
            wp_send_json_error( array( 'message' => '記事本文が空です。' ) );
        }

        if ( ! function_exists( 'node_ai_core' ) ) {
            wp_send_json_error( array( 'message' => 'AI Core が読み込まれていません。' ) );
            return;
        }

        $core = node_ai_core();
        if ( ! $core->is_enabled() ) {
            wp_send_json_error( array( 'message' => 'AI機能が無効です。設定 → Luna AI から有効化してください。' ) );
            return;
        }

        if ( isset( $_POST['fact_check_provider'] ) && ! is_string( $_POST['fact_check_provider'] ) ) {
            wp_send_json_error( array( 'message' => 'ファクトチェックの接続先が不正です。' ) );
        }
        $provider = isset( $_POST['fact_check_provider'] ) && is_string( $_POST['fact_check_provider'] ) ? sanitize_key( wp_unslash( $_POST['fact_check_provider'] ) ) : '';
        $result = $core->fact_check( $content, $post->post_title, get_current_user_id(), $post_id, $provider );

        if ( is_wp_error( $result ) ) {
            // 応答が届かなかった場合でも後から原因を追えるよう、失敗理由を記事に残す
            update_post_meta( $post_id, '_node_ai_fact_check_error', sanitize_text_field( $result->get_error_message() ) );
            node_ai_dispatch_connect_event( 'ai_failed', $post_id, 'fact_check', $result->get_error_message() );
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        // 整形・保存は自動実行（cron）と共通の処理を使う（includes/auto-check.php）
        $payload = node_ai_store_fact_check_result( $post_id, $result );
        if ( is_wp_error( $payload ) ) {
            update_post_meta( $post_id, '_node_ai_fact_check_error', sanitize_text_field( $payload->get_error_message() ) );
            node_ai_dispatch_connect_event( 'ai_failed', $post_id, 'fact_check', $payload->get_error_message() );
            wp_send_json_error( array( 'message' => $payload->get_error_message() ) );
        }

        node_ai_dispatch_connect_event( 'fact_check_completed', $post_id, 'fact_check' );
        wp_send_json_success( $payload );
    }
}

if ( ! function_exists( 'node_ai_get_proofread_data' ) ) {
    /**
     * 保存済みの校正結果を返す
     *
     * @param int $post_id 投稿ID。
     * @return array<string, mixed>|null
     */
    function node_ai_get_proofread_data( int $post_id ): ?array {
        $stored = get_post_meta( $post_id, '_node_ai_proofread', true );
        if ( ! is_string( $stored ) || '' === $stored ) {
            return null;
        }

        $data = json_decode( $stored, true );

        return is_array( $data ) && isset( $data['issues'] ) ? $data : null;
    }
}

if ( ! function_exists( 'node_ai_ajax_proofread' ) ) {
    /**
     * 誤字脱字・校正チェック AJAX ハンドラ（AI Core 経由）
     *
     * 読者からの要望で 1.3 に追加。ファクトチェックと違い公開ゲートには絡めず、
     * 執筆者向けの指摘表示のみを行う（修正の適用は人間が判断する）。
     */
    function node_ai_ajax_proofread(): void {
        check_ajax_referer( 'node_ai_proofread_action', 'nonce' );

        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( array( 'message' => '権限がありません。' ) );
        }

        $post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
        $post    = $post_id ? get_post( $post_id ) : null;
        if ( ! $post ) {
            wp_send_json_error( array( 'message' => '記事が見つかりません。' ) );
        }

        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array( 'message' => 'この記事を編集する権限がありません。' ) );
        }

        // エディタ上の未保存本文を優先し、無ければ保存済み本文を使う
        $content = isset( $_POST['content'] ) && '' !== trim( (string) wp_unslash( $_POST['content'] ) )
            ? (string) wp_unslash( $_POST['content'] )
            : (string) $post->post_content;

        $content = Luna_Public_Text::from_raw( $content );
        if ( '' === $content ) {
            wp_send_json_error( array( 'message' => '記事本文が空です。' ) );
        }

        if ( ! function_exists( 'node_ai_core' ) ) {
            wp_send_json_error( array( 'message' => 'AI Core が読み込まれていません。' ) );
        }

        $core = node_ai_core();
        if ( ! $core->is_enabled() ) {
            wp_send_json_error( array( 'message' => 'AI機能が無効です。設定 → Luna AI から有効化してください。' ) );
        }

        $result = $core->proofread( $content, get_current_user_id(), $post_id );
        if ( is_wp_error( $result ) ) {
            node_ai_dispatch_connect_event( 'ai_failed', $post_id, 'proofread', $result->get_error_message() );
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        $raw = is_array( $result ) ? (string) ( $result['text'] ?? '' ) : (string) $result;

        $data = node_ai_parse_json_response( $raw );
        if ( null === $data || ! isset( $data['issues'] ) || ! is_array( $data['issues'] ) ) {
            node_ai_dispatch_connect_event( 'ai_failed', $post_id, 'proofread', '校正結果の解析に失敗しました。' );
            wp_send_json_error( array( 'message' => '校正結果の解析に失敗しました。' ) );
        }

        $payload = array(
            'summary'    => sanitize_text_field( (string) ( $data['summary'] ?? '' ) ),
            'issues'     => array(),
            'checked_at' => current_time( 'mysql' ),
        );

        foreach ( $data['issues'] as $issue ) {
            if ( ! is_array( $issue ) ) {
                continue;
            }

            $original = sanitize_text_field( (string) ( $issue['original'] ?? '' ) );
            if ( '' === $original ) {
                continue;
            }

            // 種別はアイコン表示に使う。想定外の値は typo 扱いにフォールバック
            $type = sanitize_key( (string) ( $issue['type'] ?? '' ) );
            if ( ! in_array( $type, array( 'typo', 'grammar', 'usage', 'style', 'readability', 'meaning' ), true ) ) {
                $type = 'typo';
            }

            $payload['issues'][] = array(
                'type'       => $type,
                'original'   => $original,
                'suggestion' => sanitize_text_field( (string) ( $issue['suggestion'] ?? '' ) ),
                'reason'     => sanitize_textarea_field( (string) ( $issue['reason'] ?? '' ) ),
                'severity'   => sanitize_key( (string) ( $issue['severity'] ?? 'low' ) ),
            );
        }

        update_post_meta( $post_id, '_node_ai_proofread', wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ) );

        wp_send_json_success( $payload );
    }
}

// 登録はプラグインのメインファイルで行う
