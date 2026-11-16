-- Executado só na primeira inicialização do volume.
CREATE DATABASE ane_test OWNER ane;
\connect ane
CREATE EXTENSION IF NOT EXISTS vector;
\connect ane_test
CREATE EXTENSION IF NOT EXISTS vector;
