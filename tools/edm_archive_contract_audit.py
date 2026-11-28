#!/usr/bin/env python3
"""Read-only inspection of the EDM test WSDL. No SOAP calls or credentials."""
import sys
from lxml import etree

XS = "http://www.w3.org/2001/XMLSchema"
Q = lambda name: "{%s}%s" % (XS, name)
doc = etree.parse(sys.argv[1], etree.XMLParser(resolve_entities=False, no_network=True, load_dtd=False))
if doc.docinfo.doctype:
    raise SystemExit("Unexpected DTD")
schemas = doc.xpath("//xs:schema", namespaces={"xs": XS})
if not schemas:
    raise SystemExit("No embedded schemas; exact single WSDL required")
types = {}
elements = {}
for schema in schemas:
    ns = schema.get("targetNamespace", "")
    for child in schema:
        if child.get("name"):
            if child.tag == Q("complexType"):
                types[(ns, child.get("name"))] = child
            elif child.tag == Q("element"):
                elements[(ns, child.get("name"))] = child

def qname(node, value):
    if ":" in value:
        prefix, name = value.split(":", 1)
        return (node.nsmap[prefix], name)
    return (node.nsmap.get(None, ""), value)

def element_info(node):
    if node.get("ref"):
        return qname(node, node.get("ref"))
    schema = next(node.iterancestors(Q("schema")))
    qualified = node.getparent() is schema or node.get("form", schema.get("elementFormDefault", "unqualified")) == "qualified"
    return (schema.get("targetNamespace", "") if qualified else "", node.get("name"))

def complex_type(node):
    if node.get("ref"):
        node = elements[qname(node, node.get("ref"))]
    if node.get("type"):
        return types.get(qname(node, node.get("type")))
    return node.find(Q("complexType"))

def children(node):
    t = complex_type(node)
    if t is None:
        raise ValueError("Unresolved complex type: " + str(element_info(node)))
    found = []
    def walk(group):
        for child in group:
            if child.tag == Q("element"):
                found.append(child)
            elif child.tag in (Q("sequence"), Q("all"), Q("choice"), Q("complexContent"), Q("extension")):
                if child.tag == Q("extension") and child.get("base"):
                    base = types.get(qname(child, child.get("base")))
                    if base is not None:
                        walk(base)
                walk(child)
    walk(t)
    return found

def show(node):
    print("TYPE", element_info(node))
    for child in children(node):
        print(" ", element_info(child), "type=", child.get("type"), "min=", child.get("minOccurs","1"))

def select(node, name):
    matches = [c for c in children(node) if element_info(c)[1] == name]
    if len(matches) != 1:
        raise ValueError("Missing or ambiguous " + name)
    return matches[0]

root = elements[("http://tempuri.org/", "LoadInvoiceRequest")]
show(root)
invoice = select(root, "INVOICE")
show(invoice)
header = select(invoice, "HEADER")
show(header)
details = select(header, "INTERNETSALESDETAILS")
show(details)
for field in ("webAdresi", "odemeSekli", "odemeTarihi", "gonderiBilgileri"):
    select(details, field)
shipment = select(details, "gonderiBilgileri")
show(shipment)
carrier = select(shipment, "gonderiTasiyan")
show(carrier)
show(select(carrier, "tuzelKisi"))
# Fail closed if the confirmed wire contract changes.
assert element_info(details) == ("", "INTERNETSALESDETAILS")
for field in ("webAdresi", "odemeSekli", "odemeAracisiAdi", "odemeTarihi", "gonderiBilgileri"):
    assert element_info(select(details, field)) == ("http://tempuri.org/", field)
for node, field in ((details, "odemeTarihi"), (shipment, "gonderimTarihi")):
    d = select(node, field)
    assert qname(d, d.get("type")) == (XS, "date")
    assert element_info(d) == ("http://tempuri.org/", field)
assert element_info(select(select(carrier, "tuzelKisi"), "vkn")) == ("http://tempuri.org/", "vkn")
print("EDM archive schema metadata inspection completed")
