ALTER TABLE activity_learning_sources RENAME INDEX fk_activity_learning_sources_user TO IDX_F2B93C63A76ED395
ALTER TABLE assistant_skill DROP FOREIGN KEY FK_ASSISTANT_SKILL_ASSISTANT
ALTER TABLE assistant_skill_data_unit DROP FOREIGN KEY FK_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT
ALTER TABLE assistant_skill_data_unit DROP FOREIGN KEY FK_ASSISTANT_SKILL_DATA_UNIT_SKILL
ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_USER
ALTER TABLE canvas_documents DROP FOREIGN KEY FK_CANVAS_DOCUMENT_WORKSPACE
ALTER TABLE client_presentation CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME DEFAULT NULL
ALTER TABLE client_presentation RENAME INDEX fk_client_presentation_folder TO IDX_2A6C4A92162CB942
ALTER TABLE client_presentation RENAME INDEX fk_client_presentation_user TO IDX_2A6C4A92A76ED395
ALTER TABLE client_presentation_comment CHANGE id id BINARY(16) NOT NULL, CHANGE presentation_id presentation_id BINARY(16) NOT NULL, CHANGE recipient_id recipient_id BINARY(16) DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME DEFAULT NULL, CHANGE resolved_at resolved_at DATETIME DEFAULT NULL
ALTER TABLE client_presentation_comment RENAME INDEX idx_client_presentation_comment_recipient TO IDX_99A5D22EE92F8F78
ALTER TABLE client_presentation_recipient CHANGE id id BINARY(16) NOT NULL, CHANGE presentation_id presentation_id BINARY(16) NOT NULL, CHANGE contact_id contact_id BINARY(16) DEFAULT NULL, CHANGE sent_at sent_at DATETIME DEFAULT NULL, CHANGE opened_at opened_at DATETIME DEFAULT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME DEFAULT NULL, CHANGE review_token_issued_at review_token_issued_at DATETIME DEFAULT NULL, CHANGE review_token_expires_at review_token_expires_at DATETIME DEFAULT NULL, CHANGE review_token_consumed_at review_token_consumed_at DATETIME DEFAULT NULL
ALTER TABLE client_presentation_recipient RENAME INDEX idx_client_presentation_recipient_contact TO IDX_47F3583FE7A1254A
ALTER TABLE client_presentation_recipient RENAME INDEX idx_client_presentation_recipient_presentation TO IDX_47F3583FAB627E8B
ALTER TABLE coach_generation_attempts CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE goal_id goal_id BINARY(16) NOT NULL, CHANGE session_id session_id BINARY(16) DEFAULT NULL
ALTER TABLE coach_generation_attempts RENAME INDEX fk_coach_generation_user TO IDX_BC59793DA76ED395
ALTER TABLE coach_generation_attempts RENAME INDEX idx_coach_generation_session TO IDX_BC59793D613FECDF
ALTER TABLE coach_session_feedback RENAME INDEX fk_coach_session_feedback_goal TO IDX_B7345B08667D1AFE
ALTER TABLE coach_session_feedback RENAME INDEX fk_coach_session_feedback_user TO IDX_B7345B08A76ED395
ALTER TABLE coach_sessions RENAME INDEX fk_coach_sessions_user TO IDX_E2DC8459A76ED395
ALTER TABLE fal_kling_voice CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE fal_kling_voice DROP INDEX UNIQ_FAL_KLING_VOICE_SOURCE, ADD INDEX IDX_FAL_KLING_VOICE_SOURCE (workspace_id, source_type, source_hash)
ALTER TABLE fal_kling_voice RENAME INDEX idx_fal_kling_voice_user TO IDX_63FC4DEAA76ED395
ALTER TABLE fal_kling_voice RENAME INDEX idx_fal_kling_voice_workspace TO IDX_63FC4DEA82D40A1F
ALTER TABLE federated_identity CHANGE subject subject VARCHAR(255) NOT NULL
ALTER TABLE federated_identity RENAME INDEX idx_federated_identity_user TO IDX_31D5D2B0A76ED395
ALTER TABLE learning_activities RENAME INDEX fk_learning_activities_user TO IDX_66DD7053A76ED395
ALTER TABLE learning_activity_attempts RENAME INDEX fk_learning_attempts_goal TO IDX_8FD05778667D1AFE
ALTER TABLE learning_activity_attempts RENAME INDEX fk_learning_attempts_user TO IDX_8FD05778A76ED395
ALTER TABLE learning_mastery_snapshots RENAME INDEX fk_learning_mastery_user TO IDX_F6270028A76ED395
ALTER TABLE learning_memory_cards RENAME INDEX fk_learning_memory_user TO IDX_472653C6A76ED395
ALTER TABLE learning_memory_cards RENAME INDEX idx_learning_memory_source_activity TO IDX_472653C6BDBF3036
ALTER TABLE oauth_transaction RENAME INDEX idx_oauth_transaction_link_user TO IDX_2E16A97ADA088960
ALTER TABLE payment_webhook_event CHANGE event_id event_id VARCHAR(255) NOT NULL
ALTER TABLE privacy_erasure_asset DROP FOREIGN KEY FK_PRIVACY_ERASURE_ASSET_REQUEST
ALTER TABLE privacy_erasure_outbox DROP FOREIGN KEY FK_PRIVACY_ERASURE_OUTBOX_REQUEST
ALTER TABLE visual_studio_project CHANGE schema_version schema_version INT NOT NULL, CHANGE status status VARCHAR(32) NOT NULL
ALTER TABLE visual_studio_project RENAME INDEX fk_visual_studio_project_user TO IDX_2E218C1BA76ED395
ALTER TABLE web_ingestion_job CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE created_at created_at DATETIME NOT NULL
ALTER TABLE web_ingestion_job RENAME INDEX fk_web_ingestion_job_user TO IDX_E49F80D3A76ED395
ALTER TABLE web_monitor CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE user_id user_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) DEFAULT NULL, CHANGE last_checked_at last_checked_at DATETIME DEFAULT NULL, CHANGE next_check_at next_check_at DATETIME NOT NULL, CHANGE created_at created_at DATETIME NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL
ALTER TABLE work_folder_context_block CHANGE id id BINARY(16) NOT NULL, CHANGE workspace_id workspace_id BINARY(16) NOT NULL, CHANGE folder_id folder_id BINARY(16) NOT NULL, CHANGE source_updated_at source_updated_at DATETIME DEFAULT NULL, CHANGE indexed_at indexed_at DATETIME NOT NULL
ALTER TABLE work_folder_item CHANGE is_done is_done TINYINT(1) NOT NULL
ALTER TABLE work_folder_link RENAME INDEX idx_work_folder_link_task TO IDX_30F25F278DB60186
DROP TABLE assistant_skill
DROP TABLE assistant_skill_data_unit
DROP TABLE canvas_documents
DROP TABLE conversation_generation_run
DROP TABLE credit_reservation
DROP TABLE privacy_erasure_asset
DROP TABLE privacy_erasure_outbox
DROP TABLE privacy_erasure_request
DROP TABLE privacy_legal_hold
DROP TABLE security_audit_head
DROP TABLE security_audit_log
DROP TABLE security_rate_limit
