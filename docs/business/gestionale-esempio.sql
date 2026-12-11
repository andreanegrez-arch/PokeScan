-- Un gestionale "tipico" di un negozio italiano, per provare il collegamento
-- di Cardoscope Business (PostgreSQL). Non è il database di Cardoscope: è il
-- database del negozio, a cui Cardoscope si collega con le credenziali.
--
--   createdb gestionale_demo && psql gestionale_demo < docs/business/gestionale-esempio.sql
--
-- Come in molti gestionali, la giacenza degli articoli la calcola il
-- database stesso dai movimenti (trigger): Cardoscope scrive i movimenti e
-- non sovrascrive la giacenza.

CREATE TABLE IF NOT EXISTS anagrafica_azienda (
    id              SERIAL PRIMARY KEY,
    ragione_sociale VARCHAR(120) NOT NULL,
    partita_iva     VARCHAR(11) NOT NULL,
    indirizzo       VARCHAR(160)
);

CREATE TABLE IF NOT EXISTS articoli (
    id              SERIAL PRIMARY KEY,
    codice          VARCHAR(64) NOT NULL UNIQUE,
    descrizione     VARCHAR(200) NOT NULL,
    categoria       VARCHAR(60),
    prezzo_vendita  NUMERIC(10, 2),
    costo_medio     NUMERIC(10, 2),
    giacenza        INTEGER NOT NULL DEFAULT 0,
    aliquota_iva    INTEGER NOT NULL DEFAULT 22
);

CREATE TABLE IF NOT EXISTS movimenti_magazzino (
    id              SERIAL PRIMARY KEY,
    data            TIMESTAMP NOT NULL,
    cod_articolo    VARCHAR(64) NOT NULL REFERENCES articoli (codice),
    causale         VARCHAR(40) NOT NULL,
    quantita        INTEGER NOT NULL,
    costo           NUMERIC(10, 2),
    prezzo          NUMERIC(10, 2),
    rif_documento   VARCHAR(40),
    rif_esterno     VARCHAR(80) UNIQUE
);

CREATE TABLE IF NOT EXISTS documenti (
    id              SERIAL PRIMARY KEY,
    tipo            VARCHAR(20) NOT NULL,
    numero          VARCHAR(40) NOT NULL,
    data            DATE NOT NULL,
    cliente         VARCHAR(120),
    canale          VARCHAR(20),
    totale          NUMERIC(10, 2) NOT NULL,
    commissioni     NUMERIC(10, 2) DEFAULT 0,
    regime_iva      VARCHAR(20),
    rif_esterno     VARCHAR(80) UNIQUE
);

CREATE TABLE IF NOT EXISTS righe_documento (
    id              SERIAL PRIMARY KEY,
    documento_id    INTEGER NOT NULL REFERENCES documenti (id) ON DELETE CASCADE,
    cod_articolo    VARCHAR(64) NOT NULL,
    descrizione     VARCHAR(200),
    quantita        INTEGER NOT NULL,
    prezzo          NUMERIC(10, 2) NOT NULL,
    costo           NUMERIC(10, 2)
);

CREATE TABLE IF NOT EXISTS clienti (
    id              SERIAL PRIMARY KEY,
    ragione_sociale VARCHAR(120) NOT NULL,
    email           VARCHAR(160)
);

CREATE OR REPLACE FUNCTION aggiorna_giacenza() RETURNS trigger AS $$
BEGIN
    UPDATE articoli SET giacenza = giacenza + NEW.quantita WHERE codice = NEW.cod_articolo;
    RETURN NEW;
END $$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS movimenti_giacenza ON movimenti_magazzino;
CREATE TRIGGER movimenti_giacenza AFTER INSERT ON movimenti_magazzino
    FOR EACH ROW EXECUTE FUNCTION aggiorna_giacenza();

-- Articoli che il negozio vende già (non carte singole).
INSERT INTO anagrafica_azienda (ragione_sociale, partita_iva, indirizzo)
    SELECT 'La Tana del Drago di Esempio Srl', '01234567897', 'Via di Prova 1, 21013 Gallarate (VA)'
    WHERE NOT EXISTS (SELECT 1 FROM anagrafica_azienda);
INSERT INTO articoli (codice, descrizione, categoria, prezzo_vendita, costo_medio, giacenza) VALUES
    ('BUSTE-TOPLOADER-25', 'Toploader 35pt (25 pezzi)', 'Accessori', 4.90, 2.10, 40),
    ('SLEEVE-STD-100', 'Bustine standard (100 pezzi)', 'Accessori', 3.50, 1.40, 60)
ON CONFLICT (codice) DO NOTHING;
