<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Embedding model je nedostupný ako celok — Ollama nebeží, neodpovedá v limite,
 * je preťažená (502/503/504) alebo model nie je stiahnutý (404).
 *
 * Prečo vlastná trieda a nie holý RuntimeException: dávka (`mind:embed`) musí
 * odlíšiť „tento jeden uzol sa nedal vektorizovať" (pokračuj ďalším) od „model
 * tu nie je" (ďalších 600 pokusov skončí rovnako — skonči hneď). Dedí
 * RuntimeException, takže všetko, čo doteraz chytalo RuntimeException (recall,
 * bench, testy), sa správa presne ako predtým.
 */
class EmbeddingUnavailableException extends RuntimeException {}
