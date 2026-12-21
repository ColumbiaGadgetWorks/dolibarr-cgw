ALTER TABLE llx_onboarding_trainer_auth ADD INDEX idx_onboarding_trainer_auth_tool (entity, fk_tool, revoked_at);
