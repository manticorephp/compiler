<?php
// DOM's formerly readonly properties are public private(set)
$d = new DOMDocument;
$d->loadXML('<a x="1">t<!--c--><?p i?></a>');
$r = $d->documentElement;
$a = $r->attributes->item(0);
$t = $r->firstChild;
$i = $r->childNodes->item(2);
try { $d->nodeType = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->nodeName = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->parentNode = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->ownerDocument = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->documentElement = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->xmlEncoding = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->actualEncoding = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $d->firstElementChild = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $r->nodeType = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $r->firstChild = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $r->tagName = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $r->childElementCount = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $r->nextElementSibling = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $a->name = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $a->ownerElement = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $a->localName = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $t->length = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $t->wholeText = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { $i->target = 1; echo "written\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
var_dump($r->nodeType);
$r->firstChild->nodeValue = 'z';
echo $d->saveXML($r), "\n";
