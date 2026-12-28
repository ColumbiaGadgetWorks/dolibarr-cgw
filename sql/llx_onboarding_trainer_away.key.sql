ALTER TABLE llx_onboarding_trainer_away ADD UNIQUE INDEX uk_onboarding_trainer_away (entity, fk_adherent, day);
