// Logistics milestones, in order. Deposit Received is set when the buyer approves and uploads the SWIFT receipt. They match the CHECK constraint on orders.shipment_stage.
export const ORDER_STAGES: string[] = ["Deposit Received", "PO Issued", "In Production", "QC Passed", "Shipped", "Delivered"];
